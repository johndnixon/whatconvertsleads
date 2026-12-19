<?php
/**
 * Retries form submissions that could not be sent, using WP-Cron.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Submissions;

use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a submission safe until WhatConverts accepts it.
 *
 * How it works:
 *
 * 1. The first try is made straight away, while the visitor waits. If it fails
 *    for a reason that may pass (see can_wait()), enqueue() stores the
 *    submission in the Store and schedules a WP-Cron event that carries only
 *    the row ID.
 * 2. When the event runs, process() tries again. On success the row is
 *    deleted. On another temporary failure the next event is scheduled, further
 *    out each time (see DEFAULT_DELAYS). After the last retry, or on any failure
 *    that waiting cannot fix, the row is marked failed and kept for a while.
 *    Rejected credentials count as something that can pass: the admin can fix
 *    them. When working credentials are saved, retry_after_credentials_saved()
 *    sends every submission that was held for them, within RESUME_DELAY seconds,
 *    even one that had used up its retries.
 * 3. WordPress removes a cron event before it runs it, so if PHP dies halfway
 *    through process() nothing is left to retry that row. A daily sweep()
 *    finds pending rows that have no event and schedules them again. It also
 *    removes rows older than Store::RETENTION_DAYS.
 *
 * Why WP-Cron and not Action Scheduler: see DECISIONS.md.
 *
 * Known limits, accepted:
 *
 * - WP-Cron runs when the site gets a visit, so a quiet site retries late.
 * - A crash after WhatConverts accepted a lead but before the row was deleted
 *   makes the retry send the lead twice. WhatConverts flags duplicates.
 * - Deactivating the plugin removes its cron events (see unschedule_all()) but
 *   keeps the stored submissions. Switching the plugin back on schedules the
 *   daily sweep again plus a one-off resume sweep about 30 seconds later, which
 *   schedules a retry for everything that is still waiting.
 */
final class Queue {

	/**
	 * Cron event that retries one submission. Its only argument is the row ID.
	 */
	public const HOOK_SEND = 'whatcleads_send_submission';

	/**
	 * Daily cron event that runs sweep().
	 */
	public const HOOK_SWEEP = 'whatcleads_sweep_submissions';

	/**
	 * Fired by the Disconnect action. Everything stored is removed.
	 */
	public const HOOK_DISCONNECTED = 'whatcleads_disconnected';

	/**
	 * Seconds to wait before retry 1, 2, 3 and so on, counted from the failed
	 * try. So a submission is tried at most 1 + count() times: 5 minutes, 30
	 * minutes, 2 hours, 12 hours and 24 hours after the failure before it.
	 * Filter: whatcleads_retry_delays.
	 */
	public const DEFAULT_DELAYS = array( 300, 1800, 7200, 43200, 86400 );

	/**
	 * Delay between tries in demo mode, so a retry can be watched.
	 */
	public const DEMO_DELAY = 5;

	/**
	 * A pending row must be this many seconds old before sweep() looks at it,
	 * so a row that is being scheduled right now is left alone.
	 */
	public const SWEEP_GRACE = 600;

	/**
	 * Seconds from now to the first daily sweep.
	 */
	private const SWEEP_INTERVAL_START = 3600;

	/**
	 * Seconds to wait before the resume sweep, and before sending a submission
	 * that the resume sweep found without a retry event. The sweep is scheduled
	 * from scratch when the plugin is activated (deactivating removes it), and
	 * that is also the moment the submissions that were waiting need a new
	 * event. They do not wait for their old backoff: the time they waited while
	 * the plugin was off counts.
	 */
	public const RESUME_DELAY = 30;

	public const ERROR_QUEUE_FAILED      = 'whatcleads_queue_failed';
	public const ERROR_RETRIES_EXHAUSTED = 'whatcleads_retries_exhausted';
	public const ERROR_UNREADABLE        = 'whatcleads_unreadable_submission';

	public const RESULT_SENT    = 'sent';
	public const RESULT_RETRY   = 'retry';
	public const RESULT_FAILED  = 'failed';
	public const RESULT_SKIPPED = 'skipped';

	/**
	 * The WhatConverts API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * The table that holds waiting submissions.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Fixed time for tests, or null to use the real time.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Creates the retry queue.
	 *
	 * @param Client   $client   Sends the leads.
	 * @param Store    $store    Holds the unsent ones.
	 * @param Settings $settings Tells whether demo mode is on.
	 * @param int|null $now      Current Unix time. Tests set it.
	 */
	public function __construct( Client $client, Store $store, Settings $settings, ?int $now = null ) {
		$this->client   = $client;
		$this->store    = $store;
		$this->settings = $settings;
		$this->now      = $now;
	}

	/**
	 * Hooks into WordPress and makes sure the table exists.
	 */
	public function register(): void {
		$this->store->maybe_install();

		add_action( self::HOOK_SEND, array( $this, 'process' ) );
		add_action( self::HOOK_SWEEP, array( $this, 'sweep' ) );
		add_action( self::HOOK_DISCONNECTED, array( $this, 'clear' ) );
		add_action( 'init', array( $this, 'schedule_sweep' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'retry_after_credentials_saved' ) );
	}

	/**
	 * Whether a failed try is worth keeping the submission for.
	 *
	 * True for what Client::is_retryable() calls temporary (a timeout, rate
	 * limiting, a server error) and for rejected credentials, which are not
	 * temporary but which the admin can fix. Anything else (a refused request,
	 * a response without a lead ID) would fail the same way again.
	 *
	 * @param \WP_Error $error What Client::create_lead() returned.
	 */
	public static function can_wait( \WP_Error $error ): bool {
		return Client::is_retryable( $error ) || Client::ERROR_AUTH_FAILED === $error->get_error_code();
	}

	/**
	 * Sends the submissions that were held for bad credentials, soon after
	 * working ones are saved. Runs when the settings option changes.
	 *
	 * Each of those rows, waiting or already given up, gets a fresh set of
	 * retries and its first one RESUME_DELAY seconds from now. Nothing happens
	 * in demo mode or when the credentials were removed.
	 *
	 * @return int How many submissions were scheduled again.
	 */
	public function retry_after_credentials_saved(): int {
		if ( ! $this->settings->has_credentials() || $this->settings->is_demo_mode() ) {
			return 0;
		}

		$scheduled = 0;

		foreach ( $this->store->with_last_error( Client::ERROR_AUTH_FAILED ) as $row ) {
			wp_clear_scheduled_hook( self::HOOK_SEND, array( $row['id'] ) );

			$attempts = Store::STATUS_FAILED === $row['status'] ? 1 : max( 1, $row['attempts'] );

			$this->store->record_attempt( $row['id'], $attempts, Store::STATUS_PENDING, Client::ERROR_AUTH_FAILED, $this->now() );

			if ( $this->schedule( $row['id'], $attempts, self::RESUME_DELAY ) ) {
				++$scheduled;
			}
		}

		return $scheduled;
	}

	/**
	 * Schedules the daily sweep, unless it is already scheduled.
	 *
	 * The sweep is missing only after the plugin was activated (deactivating
	 * removes it, along with every retry event) or after something cleared the
	 * cron list. Either way the submissions that were waiting have lost their
	 * retry events, so a one-off "resume" sweep is scheduled as well.
	 */
	public function schedule_sweep(): void {
		if ( false !== wp_next_scheduled( self::HOOK_SWEEP ) ) {
			return;
		}

		$now = $this->now();

		wp_schedule_event( $now + self::SWEEP_INTERVAL_START, 'daily', self::HOOK_SWEEP );
		wp_schedule_single_event( $now + self::RESUME_DELAY, self::HOOK_SWEEP, array( true ) );
	}

	/**
	 * Stores a submission whose first try failed, and schedules the first retry.
	 *
	 * The submission stays safe even if scheduling fails: the daily sweep
	 * schedules it later.
	 *
	 * @param array<string, mixed> $fields     The fields for POST /leads.
	 * @param string               $error_code Why the first try failed.
	 * @return int|\WP_Error The row ID, or an error when nothing could be stored.
	 */
	public function enqueue( array $fields, string $error_code ): int|\WP_Error {
		$id = $this->store->insert( $fields, $this->now() );

		if ( false === $id ) {
			return new \WP_Error(
				self::ERROR_QUEUE_FAILED,
				__( 'The submission could not be saved for a later retry.', 'whatconvertsleads' ),
				array( 'status' => 500 )
			);
		}

		// The first try was the one that just failed.
		$this->store->record_attempt( $id, 1, Store::STATUS_PENDING, $error_code, $this->now() );
		$this->schedule( $id, 1 );

		return $id;
	}

	/**
	 * Tries to send one stored submission. Runs from the cron event.
	 *
	 * @param int $id Row ID.
	 * @return string One of the RESULT_ constants.
	 */
	public function process( int $id ): string {
		$row = $this->store->find( $id );

		if ( null === $row || Store::STATUS_PENDING !== $row['status'] ) {
			return self::RESULT_SKIPPED;
		}

		if ( array() === $row['fields'] ) {
			$this->store->record_attempt( $id, $row['attempts'], Store::STATUS_FAILED, self::ERROR_UNREADABLE, $this->now() );

			return self::RESULT_FAILED;
		}

		$attempts = $row['attempts'] + 1;

		// Count this try before making it. If PHP dies during the request, the
		// try is still counted and the row's time moves on, so sweep() can tell
		// it from a row nobody has touched.
		$this->store->record_attempt( $id, $attempts, Store::STATUS_PENDING, $row['last_error'], $this->now() );

		$result = $this->client->create_lead( $row['fields'] );

		if ( ! is_wp_error( $result ) ) {
			$this->store->delete( $id );

			return self::RESULT_SENT;
		}

		$code = $result->get_error_code();

		if ( self::can_wait( $result ) && $this->has_retry_left( $attempts ) ) {
			$this->store->record_attempt( $id, $attempts, Store::STATUS_PENDING, $code, $this->now() );
			$this->schedule( $id, $attempts );

			return self::RESULT_RETRY;
		}

		$this->store->record_attempt( $id, $attempts, Store::STATUS_FAILED, $code, $this->now() );

		return self::RESULT_FAILED;
	}

	/**
	 * Finds pending submissions that no cron event will retry, and schedules
	 * them again. Also removes rows older than Store::RETENTION_DAYS.
	 *
	 * The daily sweep leaves rows touched in the last SWEEP_GRACE seconds alone
	 * (one of them may be being scheduled right now) and gives the rows it
	 * finds the delay that fits the tries made so far. The resume sweep, which
	 * runs once after activation, looks at every pending row and sends it in
	 * RESUME_DELAY seconds.
	 *
	 * @param bool $resume True for the one-off sweep that follows activation.
	 * @return int How many submissions were scheduled again.
	 */
	public function sweep( bool $resume = false ): int {
		$this->store->delete_expired( $this->now() );

		$rescheduled = 0;
		$grace       = $resume ? 0 : self::SWEEP_GRACE;

		foreach ( $this->store->stale_pending( $this->now() - $grace ) as $row ) {
			if ( false !== wp_next_scheduled( self::HOOK_SEND, array( $row['id'] ) ) ) {
				continue;
			}

			// A row that was stored but never tried has attempts 0. Treat it as
			// one failed try.
			$attempts = max( 1, $row['attempts'] );

			if ( ! $this->has_retry_left( $attempts ) ) {
				$this->store->record_attempt( $row['id'], $attempts, Store::STATUS_FAILED, self::ERROR_RETRIES_EXHAUSTED, $this->now() );
				continue;
			}

			if ( $this->schedule( $row['id'], $attempts, $resume ? self::RESUME_DELAY : null ) ) {
				++$rescheduled;
			}
		}

		return $rescheduled;
	}

	/**
	 * Removes every stored submission and every scheduled retry. Runs when the
	 * admin disconnects.
	 */
	public function clear(): void {
		wp_unschedule_hook( self::HOOK_SEND );
		$this->store->delete_all();
	}

	/**
	 * Removes all of this plugin's cron events. Runs when the plugin is
	 * deactivated and when it is uninstalled. Static, so those can call it
	 * without building the rest of the plugin.
	 */
	public static function unschedule_all(): void {
		wp_unschedule_hook( self::HOOK_SEND );
		wp_unschedule_hook( self::HOOK_SWEEP );
	}

	/**
	 * Whether a submission that has been tried $attempts times may be tried again.
	 *
	 * @param int $attempts Tries made so far, including the first.
	 */
	private function has_retry_left( int $attempts ): bool {
		return $attempts >= 1 && $attempts <= count( $this->delays() );
	}

	/**
	 * Schedules the retry that follows the given number of tries.
	 *
	 * @param int      $id       Row ID.
	 * @param int      $attempts Tries made so far, including the first.
	 * @param int|null $delay    Seconds to wait, or null for the delay that follows this many tries.
	 * @return bool False when no retry is left or WordPress would not schedule it.
	 */
	private function schedule( int $id, int $attempts, ?int $delay = null ): bool {
		if ( ! $this->has_retry_left( $attempts ) ) {
			return false;
		}

		$delays = $this->delays();
		$result = wp_schedule_single_event( $this->now() + ( $delay ?? $delays[ $attempts - 1 ] ), self::HOOK_SEND, array( $id ), true );

		return true === $result;
	}

	/**
	 * Seconds to wait before each retry. In demo mode they are all
	 * DEMO_DELAY, so that a retry can be watched.
	 *
	 * @return array<int, int>
	 */
	private function delays(): array {
		$delays = apply_filters( 'whatcleads_retry_delays', self::DEFAULT_DELAYS );
		$delays = is_array( $delays ) ? array_values( array_filter( array_map( 'intval', $delays ), static fn( int $delay ): bool => $delay > 0 ) ) : array();

		if ( array() === $delays ) {
			$delays = self::DEFAULT_DELAYS;
		}

		return $this->settings->is_demo_mode() ? array_fill( 0, count( $delays ), self::DEMO_DELAY ) : $delays;
	}

	/**
	 * The current time as a Unix timestamp, or the fixed time given to the constructor.
	 */
	private function now(): int {
		return $this->now ?? time();
	}
}
