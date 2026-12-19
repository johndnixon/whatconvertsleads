<?php

/**
 * Tests that uninstalling removes everything the plugin stored, and nothing else.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit;

use Brain\Monkey\Functions;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Submissions\Store;
use WHATCLEADS\Uninstaller;

/**
 * @covers \WHATCLEADS\Uninstaller
 */
final class UninstallerTest extends TestCase
{

    /**
     * A stand-in for WordPress's database object that notes what it is asked.
     *
     * @var object
     */
    private $db;

    /**
     * Options removed, in order.
     *
     * @var array<int, string>
     */
    private array $deleted_options = array();

    /**
     * Transients removed by name, in order.
     *
     * @var array<int, string>
     */
    private array $deleted_transients = array();

    /**
     * Cron hooks cleared, in order.
     *
     * @var array<int, string>
     */
    private array $unscheduled = array();

    private bool $multisite = false;

    /**
     * Ids of the sites in the network.
     *
     * @var array<int, int>
     */
    private array $sites = array();

    /**
     * What happened on a network, in order.
     *
     * @var array<int, string>
     */
    private array $site_log = array();

    /**
     * @var mixed
     */
    private $wpdb_backup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb_backup        = $GLOBALS['wpdb'] ?? null;
        $this->deleted_options    = array();
        $this->deleted_transients = array();
        $this->unscheduled        = array();
        $this->multisite          = false;
        $this->sites              = array();
        $this->site_log           = array();

        $this->db = new class() {
            public string $prefix = 'wp_';

            public string $options = 'wp_options';

            /**
             * @var array<int, string>
             */
            public array $queries = array();

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, string ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), array_map('addslashes', $args));
            }

            public function query(string $query)
            {
                $this->queries[] = $query;

                return 0;
            }
        };
        $GLOBALS['wpdb'] = $this->db;

        Functions\when('is_multisite')->alias(fn(): bool => $this->multisite);
        Functions\when('get_sites')->alias(
            function (array $args): array {
                $this->site_log[] = 'get_sites:' . json_encode($args);

                return $this->sites;
            }
        );
        Functions\when('switch_to_blog')->alias(
            function (int $id): bool {
                $this->site_log[] = "switch:$id";
                $this->db->prefix  = "wp_{$id}_";
                $this->db->options = "wp_{$id}_options";

                return true;
            }
        );
        Functions\when('restore_current_blog')->alias(
            function (): bool {
                $this->site_log[] = 'restore';
                $this->db->prefix  = 'wp_';
                $this->db->options = 'wp_options';

                return true;
            }
        );
        Functions\when('wp_unschedule_hook')->alias(
            function (string $hook): int {
                $this->unscheduled[] = $hook;

                return 0;
            }
        );
        Functions\when('delete_option')->alias(
            function (string $name): bool {
                $this->deleted_options[] = $name;
                unset($this->options[$name]);

                return true;
            }
        );
        Functions\when('delete_transient')->alias(
            function (string $name): bool {
                $this->deleted_transients[] = $name;

                return true;
            }
        );
    }

    protected function tearDown(): void
    {
        if (null === $this->wpdb_backup) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->wpdb_backup;
        }

        parent::tearDown();
    }

    /**
     * Everything the plugin keeps in options, plus things that belong to others.
     */
    private function fill_options(): void
    {
        $this->options = array(
            Settings::OPTION                => array('api_token' => 'tok', 'api_secret' => 'secret'),
            Store::DB_VERSION_OPTION        => Store::DB_VERSION,
            DemoLeads::OPTION               => array('leads' => array()),
            DemoFailures::OPTION            => 2,
            LeadsService::KEY_INDEX_OPTION  => array('whatcleads_leads_aaa', 'whatcleads_leads_bbb'),
            'blogname'                      => 'My site',
            'another_plugins_option'        => 'keep me',
            'whatcleads_not_ours_by_design' => 'a name that only looks like ours',
        );
    }

    // ---- one site ------------------------------------------------------------------------

    public function test_every_option_the_plugin_keeps_is_removed(): void
    {
        $this->fill_options();

        Uninstaller::run();

        $this->assertSame(
            array('blogname', 'another_plugins_option', 'whatcleads_not_ours_by_design'),
            array_keys($this->options),
            'Only the plugin\'s own options are gone.'
        );
        $this->assertEqualsCanonicalizing(
            array(
                Settings::OPTION,
                Store::DB_VERSION_OPTION,
                DemoLeads::OPTION,
                DemoFailures::OPTION,
                LeadsService::KEY_INDEX_OPTION,
            ),
            $this->deleted_options
        );
    }

    public function test_the_api_token_and_secret_are_gone(): void
    {
        $this->fill_options();

        Uninstaller::run();

        $this->assertFalse((new Settings())->has_credentials());
    }

    public function test_the_table_is_dropped(): void
    {
        Uninstaller::run();

        $this->assertContains('DROP TABLE IF EXISTS wp_whatcleads_submissions', $this->db->queries);
    }

    public function test_the_scheduled_tasks_are_cleared(): void
    {
        Uninstaller::run();

        $this->assertEqualsCanonicalizing(array('whatcleads_send_submission', 'whatcleads_sweep_submissions'), $this->unscheduled);
    }

    public function test_cached_lead_pages_are_removed_by_the_names_the_index_holds(): void
    {
        $this->fill_options();

        Uninstaller::run();

        $this->assertSame(
            array('whatcleads_leads_aaa', 'whatcleads_leads_bbb'),
            array_values(array_diff($this->deleted_transients, array(\WHATCLEADS\Admin\ActivationRedirect::FLAG_TRANSIENT)))
        );
    }

    public function test_the_note_that_opens_settings_after_activation_is_removed(): void
    {
        Uninstaller::run();

        $this->assertContains('whatcleads_activated', $this->deleted_transients);
    }

    public function test_transients_are_also_found_by_their_name_prefix(): void
    {
        Uninstaller::run();

        $deletes = array_values(
            array_filter($this->db->queries, static fn(string $q): bool => str_starts_with($q, 'DELETE'))
        );

        $this->assertSame(
            array(
                "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_whatcleads\\\\_leads\\\\_%'",
                "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_whatcleads\\\\_leads\\\\_%'",
                "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_whatcleads\\\\_rl\\\\_%'",
                "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_whatcleads\\\\_rl\\\\_%'",
            ),
            $deletes,
            'Four deletes: two prefixes, each for the value and its timeout. The underscores are escaped so they match only themselves.'
        );
    }

    public function test_it_runs_cleanly_when_nothing_was_ever_stored(): void
    {
        $this->options = array();

        Uninstaller::run();

        $this->assertSame(array(), $this->options);
        $this->addToAssertionCount(1);
    }

    // ---- a network -----------------------------------------------------------------------

    public function test_on_a_network_every_site_is_cleaned_and_then_restored(): void
    {
        $this->multisite = true;
        $this->sites     = array(3, 5);

        Uninstaller::run();

        $this->assertSame(
            array('get_sites:{"fields":"ids","number":0}', 'switch:3', 'restore', 'switch:5', 'restore'),
            $this->site_log,
            'All sites are asked for (number 0 means no limit), and each is left before the next.'
        );
        $this->assertContains('DROP TABLE IF EXISTS wp_3_whatcleads_submissions', $this->db->queries);
        $this->assertContains('DROP TABLE IF EXISTS wp_5_whatcleads_submissions', $this->db->queries);
        $this->assertNotContains('DROP TABLE IF EXISTS wp_whatcleads_submissions', $this->db->queries);
        $this->assertContains("DELETE FROM wp_5_options WHERE option_name LIKE '\\\\_transient\\\\_whatcleads\\\\_rl\\\\_%'", $this->db->queries);
    }

    public function test_a_failure_on_one_site_still_leaves_that_site(): void
    {
        $this->multisite = true;
        $this->sites     = array(3);
        Functions\when('wp_unschedule_hook')->alias(
            static function (): void {
                throw new \RuntimeException('boom');
            }
        );

        try {
            Uninstaller::run();
            $this->fail('Expected the failure to be passed on.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('restore', end($this->site_log));
    }

    public function test_a_single_site_is_never_switched(): void
    {
        Uninstaller::run();

        $this->assertSame(array(), $this->site_log);
    }

	// ---- nothing is left behind as the plugin grows ----------------------------------------

    /**
     * Names the plugin declares for things it stores: constants called ...OPTION
     * ..., ...PREFIX or ...TRANSIENT whose value starts with whatcleads_.
     *
     * @return array<string, string> Value => where it is declared.
     */
    private function declared_storage_names(): array
    {
        $found    = array();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/includes'));

        foreach ($iterator as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/const\s+([A-Z_]*(?:OPTION|PREFIX|TRANSIENT))\s*=\s*\'(whatcleads_[a-z0-9_]+)\'/', $source, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $found[$match[2]] = $file->getBasename() . '::' . $match[1];
                }
            }
        }

        return $found;
    }

    public function test_every_option_and_prefix_the_plugin_declares_is_removed_on_uninstall(): void
    {
        $declared = $this->declared_storage_names();

        $this->assertGreaterThanOrEqual(8, count($declared), 'The search for declarations still finds them.');

        $this->fill_options();
        Uninstaller::run();

        $patterns = implode("\n", $this->db->queries);
        foreach ($declared as $name => $where) {
            $removed_as_option = in_array($name, $this->deleted_options, true) || in_array($name, $this->deleted_transients, true);
            // As it reaches the database: LIKE-escaped, then quoted by prepare().
            $removed_as_prefix = str_contains($patterns, addslashes(addcslashes($name, '_%\\')));

            $this->assertTrue(
                $removed_as_option || $removed_as_prefix,
                "$where ($name) is stored by the plugin but Uninstaller does not remove it. Add it to Uninstaller."
            );
        }
    }

    public function test_the_prefixes_are_the_ones_the_plugin_really_uses(): void
    {
        $this->assertStringStartsWith('whatcleads_', RateLimiter::KEY_PREFIX);
        $this->assertStringStartsWith('whatcleads_', LeadsService::KEY_PREFIX);
    }
}
