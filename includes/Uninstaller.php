<?php
/**
 * Removes everything the plugin stored. Runs when the plugin is deleted.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS;

use WHATCLEADS\Admin\ActivationRedirect;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Submissions\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Called by uninstall.php, which WordPress runs when the plugin is deleted
 * (from the Plugins screen, from WP-CLI, or through the question this plugin
 * asks when it is deactivated). Deactivating alone removes nothing but the
 * scheduled tasks.
 *
 * What the plugin stores, and where it is removed:
 *
 * - Settings (the API token and secret): the whatcleads_settings option.
 * - Submissions waiting to be sent: the plugin's own table, and the version
 *   option that goes with it (Store::drop()).
 * - Scheduled tasks: the retry events and the daily sweep.
 * - Cached lead pages: transients, found through the index option and also
 *   by name prefix.
 * - Rate-limit counters: transients, found by name prefix.
 * - Demo mode's own data: the demo leads and the demo failure count.
 *
 * Nothing is stored anywhere else: no user data, post data or files. A test
 * (UninstallerTest) keeps this list honest by checking that every option or
 * prefix constant the plugin declares is removed here.
 *
 * Leads already in WhatConverts are not touched: this plugin only reads them,
 * and sends new ones.
 */
final class Uninstaller {

	/**
	 * Removes the plugin's data from this site, or from every site of a network.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::remove_site_data();

			return;
		}

		// A network deletes a plugin once, but it may have stored data on any site.
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				self::remove_site_data();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Removes what one site holds.
	 */
	private static function remove_site_data(): void {
		Queue::unschedule_all();
		( new Store() )->drop();

		delete_transient( ActivationRedirect::FLAG_TRANSIENT );

		LeadsService::flush();
		self::remove_transients_by_prefix( array( LeadsService::KEY_PREFIX, RateLimiter::KEY_PREFIX ) );

		foreach ( array( Settings::OPTION, DemoLeads::OPTION, DemoFailures::OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Removes transients (and their timeout entries) whose names start with any
	 * of the prefixes. Only transients kept in the database can be found this
	 * way. On a site with a persistent object cache they sit in the cache and
	 * expire on their own within minutes.
	 *
	 * @param array<int, string> $prefixes Start of the transient names.
	 */
	private static function remove_transients_by_prefix( array $prefixes ): void {
		global $wpdb;

		foreach ( $prefixes as $prefix ) {
			foreach ( array( '_transient_', '_transient_timeout_' ) as $kind ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing our own transients at uninstall.
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is WordPress's own.
						$wpdb->esc_like( $kind . $prefix ) . '%'
					)
				);
			}
		}
	}
}
