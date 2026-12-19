<?php
/**
 * Tests for the retry queue.
 *
 * The real Client and Settings are used. Only the HTTP request and WordPress's
 * cron functions are faked, and the rows live in an InMemoryStore.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Submissions;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\Store;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Submissions\Queue
 */
final class QueueTest extends TestCase {

	private const NOW = 1797000000; // 2026-12-11 14:40:00 UTC.

	private InMemoryStore $store;

	private Settings $settings;

	/**
	 * Cron events WordPress was asked to schedule: array( time, hook, args ).
	 *
	 * @var array<int, array{0: int, 1: string, 2: array<int, mixed>}>
	 */
	private array $events = array();

	/**
	 * What wp_remote_request() returns next, one entry per call. The last one repeats.
	 *
	 * @var array<int, mixed>
	 */
	private array $http = array();

	/**
	 * How many requests were made.
	 */
	private int $requests = 0;

	/**
	 * Return value of wp_schedule_single_event(). Tests set false to see a refusal.
	 *
	 * @var mixed
	 */
	private $schedule_result = true;

	protected function setUp(): void {
		parent::setUp();

		$this->store    = new InMemoryStore();
		$this->settings = new Settings();

		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $time, string $hook, array $args = array(), bool $wp_error = false ) {
				if ( true !== $this->schedule_result ) {
					return $this->schedule_result;
				}

				$this->events[] = array( $time, $hook, $args );

				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			function ( string $hook, array $args = array() ) {
				foreach ( $this->events as $event ) {
					if ( $event[1] === $hook && $event[2] === $args ) {
						return $event[0];
					}
				}

				return false;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( string $hook, array $args = array() ): int {
				$before       = count( $this->events );
				$this->events = array_values( array_filter( $this->events, static fn( array $event ): bool => ! ( $event[1] === $hook && $event[2] === $args ) ) );

				return $before - count( $this->events );
			}
		);
		Functions\when( 'wp_unschedule_hook' )->alias(
			function ( string $hook ): int {
				$before       = count( $this->events );
				$this->events = array_values( array_filter( $this->events, static fn( array $event ): bool => $event[1] !== $hook ) );

				return $before - count( $this->events );
			}
		);
		Functions\when( 'wp_remote_request' )->alias(
			function () {
				++$this->requests;
				$next = count( $this->http ) > 1 ? array_shift( $this->http ) : ( $this->http[0] ?? $this->response( 200, array( 'lead_id' => 5001 ) ) );

				if ( $next instanceof \Throwable ) {
					throw $next;
				}

				return $next;
			}
		);
	}

	private function queue(): Queue {
		return new Queue( new Client( $this->settings ), $this->store, $this->settings, self::NOW );
	}

	/**
	 * Real credentials, so requests go through the faked HTTP function.
	 */
	private function live(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => 'token123', 'api_secret' => 'secret456' ) ) );
	}

	private function demo( string $suffix = '' ): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN . $suffix, 'api_secret' => 'anything' ) ) );
	}

	/**
	 * @param array<string, mixed>|string $body
	 * @return array<string, mixed>
	 */
	private function response( int $status, $body ): array {
		return array(
			'response' => array( 'code' => $status, 'message' => '' ),
			'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			'headers'  => array(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function fields(): array {
		return array(
			'lead_type'         => 'web_form',
			'send_notification' => false,
			'email_address'     => 'ada@example.com',
			'additional_fields' => array( 'Name' => 'Ada Lovelace' ),
		);
	}

	/**
	 * Stores a submission the way Handler will: the first try failed.
	 */
	private function enqueue( string $code = 'whatcleads_server_error' ): int {
		$id = $this->queue()->enqueue( $this->fields(), $code );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * @return array<int, array{0: int, 1: string, 2: array<int, mixed>}>
	 */
	private function send_events(): array {
		return array_values( array_filter( $this->events, static fn( array $event ): bool => Queue::HOOK_SEND === $event[1] ) );
	}

	// ---- register --------------------------------------------------------------

	public function test_register_installs_the_table_and_adds_the_hooks(): void {
		$queue = $this->queue();

		Actions\expectAdded( Queue::HOOK_SEND )->once()->with( array( $queue, 'process' ) );
		Actions\expectAdded( Queue::HOOK_SWEEP )->once()->with( array( $queue, 'sweep' ) );
		Actions\expectAdded( 'whatcleads_disconnected' )->once()->with( array( $queue, 'clear' ) );
		Actions\expectAdded( 'init' )->once()->with( array( $queue, 'schedule_sweep' ) );

		$queue->register();

		$this->assertTrue( $this->store->installed );
	}

	public function test_the_disconnect_hook_name_is_the_one_the_settings_controller_fires(): void {
		$this->assertSame( 'whatcleads_disconnected', Queue::HOOK_DISCONNECTED );
		$this->assertStringContainsString( "'whatcleads_disconnected'", (string) file_get_contents( WHATCLEADS_DIR . 'includes/Rest/SettingsController.php' ) );
	}

	public function test_schedule_sweep_schedules_a_daily_event_once(): void {
		$calls = array();
		Functions\when( 'wp_schedule_event' )->alias(
			function ( int $time, string $recurrence, string $hook ) use ( &$calls ) {
				$calls[]        = array( $time, $recurrence, $hook );
				$this->events[] = array( $time, $hook, array() );

				return true;
			}
		);

		$queue = $this->queue();
		$queue->schedule_sweep();
		$queue->schedule_sweep();

		$this->assertSame( array( array( self::NOW + 3600, 'daily', Queue::HOOK_SWEEP ) ), $calls );
	}

	/**
	 * Fakes wp_schedule_event the way WordPress does: the event joins the list.
	 */
	private function fake_recurring_events(): void {
		Functions\when( 'wp_schedule_event' )->alias(
			function ( int $time, string $recurrence, string $hook, array $args = array() ) {
				$this->events[] = array( $time, $hook, $args );

				return true;
			}
		);
	}

	/**
	 * Runs every sweep event that is due, the way WP-Cron would.
	 */
	private function run_due_sweeps( Queue $queue, int $at ): void {
		foreach ( $this->events as $event ) {
			if ( Queue::HOOK_SWEEP === $event[1] && $event[0] <= $at ) {
				$queue->sweep( ...$event[2] );
			}
		}
	}

	public function test_a_submission_waiting_when_the_plugin_is_deactivated_is_sent_soon_after_it_is_activated_again(): void {
		$this->live();
		$this->fake_recurring_events();

		// A visitor sends the form and WhatConverts cannot take it: it is stored and a retry is scheduled.
		$id = $this->enqueue( 'whatcleads_timeout' );
		$this->assertCount( 1, $this->send_events() );

		// The admin deactivates the plugin. Every scheduled task goes.
		Queue::unschedule_all();
		$this->assertSame( array(), $this->events );

		// A little later the admin activates it again, and the next request registers the plugin.
		$queue = new Queue( new Client( $this->settings ), $this->store, $this->settings, self::NOW + 120 );
		$queue->schedule_sweep();

		// WP-Cron runs whatever is due half a minute later.
		$this->run_due_sweeps( $queue, self::NOW + 120 + Queue::RESUME_DELAY );

		$this->assertSame(
			array( array( self::NOW + 120 + Queue::RESUME_DELAY, Queue::HOOK_SEND, array( $id ) ) ),
			$this->send_events(),
			'The waiting submission has a send event again, soon.'
		);
	}

	public function test_schedule_sweep_also_schedules_one_resume_sweep_when_the_daily_one_was_missing(): void {
		$this->fake_recurring_events();

		$queue = $this->queue();
		$queue->schedule_sweep();
		$queue->schedule_sweep();

		$this->assertSame(
			array(
				array( self::NOW + 3600, Queue::HOOK_SWEEP, array() ),
				array( self::NOW + Queue::RESUME_DELAY, Queue::HOOK_SWEEP, array( true ) ),
			),
			$this->events,
			'Once each, however many requests come.'
		);
	}

	public function test_schedule_sweep_does_not_resume_when_the_daily_sweep_is_already_scheduled(): void {
		$this->fake_recurring_events();
		$this->events[] = array( self::NOW + 900, Queue::HOOK_SWEEP, array() );

		$this->queue()->schedule_sweep();

		$this->assertCount( 1, $this->events );
	}

	public function test_the_resume_sweep_looks_at_rows_touched_a_moment_ago(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                        = array();
		$this->store->rows[ $id ]['updated'] = self::NOW - 5;

		$this->assertSame( 0, $this->queue()->sweep(), 'The daily sweep leaves it.' );
		$this->assertSame( 1, $this->queue()->sweep( true ) );
		$this->assertSame( array( array( self::NOW + Queue::RESUME_DELAY, Queue::HOOK_SEND, array( $id ) ) ), $this->send_events() );
	}

	public function test_the_resume_comes_within_a_minute(): void {
		$this->assertGreaterThan( 0, Queue::RESUME_DELAY );
		$this->assertLessThanOrEqual( 60, Queue::RESUME_DELAY, 'An admin who just activated the plugin should not have to wait long.' );
	}

	public function test_the_resume_sweep_ignores_the_backoff_the_row_had_reached(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                         = array();
		$this->store->rows[ $id ]['attempts'] = 5; // Next backoff would be 24 hours.
		$this->store->rows[ $id ]['updated']  = self::NOW - 7200;

		$this->queue()->sweep( true );

		$this->assertSame( self::NOW + Queue::RESUME_DELAY, $this->send_events()[0][0] );
	}

	public function test_the_resume_sweep_leaves_rows_that_still_have_an_event_and_failed_rows(): void {
		$this->live();
		$waiting = $this->enqueue();
		$failed  = $this->enqueue();
		$this->store->rows[ $failed ]['status'] = 'failed';

		$this->assertSame( 0, $this->queue()->sweep( true ) );
		$this->assertCount( 2, $this->send_events(), 'No second event for the waiting row, none for the failed one.' );
		$this->assertSame( 'pending', $this->store->rows[ $waiting ]['status'] );
	}

	public function test_the_resume_sweep_marks_a_row_failed_when_no_retry_is_left(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                         = array();
		$this->store->rows[ $id ]['attempts'] = 6;
		$this->store->rows[ $id ]['updated']  = self::NOW - 5;

		$this->queue()->sweep( true );

		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
		$this->assertSame( array(), $this->send_events() );
	}

	public function test_the_resume_event_is_removed_with_the_other_scheduled_tasks_on_deactivation(): void {
		$this->fake_recurring_events();
		$this->queue()->schedule_sweep();
		$this->assertCount( 2, $this->events );

		Queue::unschedule_all();

		$this->assertSame( array(), $this->events );
	}

	// ---- enqueue ---------------------------------------------------------------

	public function test_enqueue_stores_the_submission_and_schedules_the_first_retry(): void {
		$this->live();

		$id = $this->enqueue( 'whatcleads_timeout' );

		$this->assertSame( $this->fields(), $this->store->rows[ $id ]['fields'] );
		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'] );
		$this->assertSame( 1, $this->store->rows[ $id ]['attempts'], 'The try that failed counts.' );
		$this->assertSame( 'whatcleads_timeout', $this->store->rows[ $id ]['last_error'] );
		$this->assertSame( array( array( self::NOW + 300, Queue::HOOK_SEND, array( $id ) ) ), $this->send_events() );
	}

	public function test_the_cron_event_carries_only_the_row_id(): void {
		$this->live();
		$this->enqueue();

		$this->assertNotContains( 'ada@example.com', array_merge( ...array_map( static fn( array $e ): array => array_map( 'strval', $e[2] ), $this->events ) ) );
		$this->assertIsInt( $this->send_events()[0][2][0] );
		$this->assertCount( 1, $this->send_events()[0][2] );
	}

	public function test_enqueue_returns_an_error_when_nothing_could_be_stored(): void {
		$this->live();
		$this->store->insert_fails = true;

		$result = $this->queue()->enqueue( $this->fields(), 'whatcleads_timeout' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Queue::ERROR_QUEUE_FAILED, $result->get_error_code() );
		$this->assertSame( array(), $this->send_events() );
	}

	public function test_enqueue_keeps_the_submission_when_scheduling_fails(): void {
		$this->live();
		$this->schedule_result = false;

		$id = $this->enqueue();

		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'] );
		$this->assertSame( array(), $this->send_events(), 'Nothing is scheduled; the daily sweep will do it.' );
	}

	// ---- process: outcomes -------------------------------------------------------

	public function test_a_retry_that_succeeds_sends_the_lead_and_deletes_the_row(): void {
		$this->live();
		$id = $this->enqueue();
		$this->http = array( $this->response( 200, array( 'lead_id' => 777 ) ) );

		$this->assertSame( Queue::RESULT_SENT, $this->queue()->process( $id ) );

		$this->assertSame( array(), $this->store->rows );
		$this->assertSame( 1, $this->requests );
	}

	public function test_the_stored_fields_are_what_gets_sent(): void {
		$this->live();
		$id   = $this->enqueue();
		$sent = null;
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ) use ( &$sent ) {
				$sent = $args['body'];

				return $this->response( 200, array( 'lead_id' => 1 ) );
			}
		);

		$this->queue()->process( $id );

		parse_str( (string) $sent, $fields );
		$this->assertSame( 'ada@example.com', $fields['email_address'] );
		$this->assertSame( 'Ada Lovelace', $fields['additional_fields']['Name'] );
		$this->assertSame( 'false', $fields['send_notification'] );
	}

	/**
	 * @dataProvider provide_temporary_failures
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   Error code the client gives.
	 */
	public function test_a_temporary_failure_schedules_the_next_retry_further_out( int $status, string $code ): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( $this->response( $status, array( 'error_message' => 'nope' ) ) );

		$this->assertSame( Queue::RESULT_RETRY, $this->queue()->process( $id ) );

		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'] );
		$this->assertSame( 2, $this->store->rows[ $id ]['attempts'] );
		$this->assertSame( $code, $this->store->rows[ $id ]['last_error'] );
		$this->assertSame( array( self::NOW + 300, self::NOW + 1800 ), array_column( $this->send_events(), 0 ) );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_temporary_failures(): array {
		return array(
			'rate limited' => array( 429, Client::ERROR_RATE_LIMITED ),
			'server error' => array( 500, Client::ERROR_SERVER ),
			'bad gateway'  => array( 502, Client::ERROR_SERVER ),
		);
	}

	public function test_a_dropped_connection_is_retried(): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds' ) );

		$this->assertSame( Queue::RESULT_RETRY, $this->queue()->process( $id ) );
		$this->assertSame( Client::ERROR_TIMEOUT, $this->store->rows[ $id ]['last_error'] );
	}

	/**
	 * @dataProvider provide_permanent_failures
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   Error code the client gives.
	 */
	public function test_a_failure_that_waiting_cannot_fix_is_not_retried( int $status, string $code ): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( $this->response( $status, array( 'error_message' => 'nope' ) ) );

		$this->assertSame( Queue::RESULT_FAILED, $this->queue()->process( $id ) );

		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
		$this->assertSame( $code, $this->store->rows[ $id ]['last_error'] );
		$this->assertCount( 1, $this->send_events(), 'Only the first retry, scheduled by enqueue(), exists.' );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_permanent_failures(): array {
		return array(
			'request refused' => array( 400, Client::ERROR_REJECTED ),
		);
	}

	// ---- rejected credentials -------------------------------------------------------

	public function test_rejected_credentials_are_retried_like_a_temporary_failure(): void {
		$this->live();
		$id         = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$this->http = array( $this->response( 401, array( 'error_message' => 'nope' ) ) );

		$this->assertSame( Queue::RESULT_RETRY, $this->queue()->process( $id ) );

		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'] );
		$this->assertSame( Client::ERROR_AUTH_FAILED, $this->store->rows[ $id ]['last_error'] );
		$this->assertCount( 2, $this->send_events() );
	}

	public function test_rejected_credentials_that_use_up_every_retry_end_failed_but_the_row_is_kept(): void {
		$this->live();
		$id = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$this->store->record_attempt( $id, count( Queue::DEFAULT_DELAYS ), Store::STATUS_PENDING, Client::ERROR_AUTH_FAILED, self::NOW - 5 );
		$this->http = array( $this->response( 401, array( 'error_message' => 'nope' ) ) );

		$this->assertSame( Queue::RESULT_FAILED, $this->queue()->process( $id ) );

		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
		$this->assertSame( Client::ERROR_AUTH_FAILED, $this->store->rows[ $id ]['last_error'] );
	}

	public function test_saving_working_credentials_sends_what_was_held_for_them(): void {
		$this->live();
		$waiting = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$gave_up = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$this->store->record_attempt( $gave_up, 6, Store::STATUS_FAILED, Client::ERROR_AUTH_FAILED, self::NOW - 90000 );
		$other_failed = $this->enqueue( Client::ERROR_SERVER );
		$this->store->record_attempt( $other_failed, 6, Store::STATUS_FAILED, Client::ERROR_SERVER, self::NOW - 90000 );
		$other_waiting = $this->enqueue( Client::ERROR_SERVER );

		$scheduled = $this->queue()->retry_after_credentials_saved();

		$this->assertSame( 2, $scheduled );

		// The waiting row keeps one event, now 30 seconds away instead of 5 minutes.
		$this->assertSame( 'pending', $this->store->rows[ $waiting ]['status'] );
		$this->assertSame( self::NOW + Queue::RESUME_DELAY, wp_next_scheduled( Queue::HOOK_SEND, array( $waiting ) ) );
		$this->assertCount( 1, array_filter( $this->send_events(), static fn( array $e ): bool => array( $waiting ) === $e[2] ) );

		// The row that gave up has a fresh set of retries.
		$this->assertSame( 'pending', $this->store->rows[ $gave_up ]['status'] );
		$this->assertSame( 1, $this->store->rows[ $gave_up ]['attempts'] );
		$this->assertSame( self::NOW + Queue::RESUME_DELAY, wp_next_scheduled( Queue::HOOK_SEND, array( $gave_up ) ) );

		// Rows held for other reasons are left alone.
		$this->assertSame( 'failed', $this->store->rows[ $other_failed ]['status'] );
		$this->assertSame( self::NOW + 300, wp_next_scheduled( Queue::HOOK_SEND, array( $other_failed ) ), 'Its event was not touched.' );
		$this->assertSame( self::NOW + 300, wp_next_scheduled( Queue::HOOK_SEND, array( $other_waiting ) ) );
	}

	public function test_a_row_that_was_held_for_credentials_is_sent_when_its_new_event_runs(): void {
		$this->live();
		$id = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$this->store->record_attempt( $id, 6, Store::STATUS_FAILED, Client::ERROR_AUTH_FAILED, self::NOW - 90000 );
		$this->queue()->retry_after_credentials_saved();
		$this->http = array( $this->response( 200, array( 'lead_id' => 77 ) ) );

		$this->assertSame( Queue::RESULT_SENT, $this->queue()->process( $id ) );
		$this->assertArrayNotHasKey( $id, $this->store->rows );
	}

	public function test_nothing_is_scheduled_without_credentials_or_in_demo_mode(): void {
		$this->live();
		$id = $this->enqueue( Client::ERROR_AUTH_FAILED );
		$this->store->record_attempt( $id, 6, Store::STATUS_FAILED, Client::ERROR_AUTH_FAILED, self::NOW - 90000 );

		$this->settings->clear();
		$this->assertSame( 0, $this->queue()->retry_after_credentials_saved() );

		$this->demo();
		$this->assertSame( 0, $this->queue()->retry_after_credentials_saved() );

		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
	}

	public function test_the_queue_listens_for_a_change_of_the_settings_option(): void {
		$queue = $this->queue();

		Actions\expectAdded( 'update_option_' . Settings::OPTION )->once()->with( array( $queue, 'retry_after_credentials_saved' ) );

		$queue->register();
	}

	/**
	 * @dataProvider provide_what_can_wait
	 *
	 * @param string $code      Error code.
	 * @param bool   $retryable Whether the client calls it temporary.
	 * @param bool   $expected  Whether a submission is kept for it.
	 */
	public function test_which_failures_are_worth_waiting_for( string $code, bool $retryable, bool $expected ): void {
		$error = new \WP_Error( $code, 'x', array( 'status' => 0, 'retryable' => $retryable ) );

		$this->assertSame( $expected, Queue::can_wait( $error ) );
	}

	/**
	 * @return array<string, array{string, bool, bool}>
	 */
	public function provide_what_can_wait(): array {
		return array(
			'server error'        => array( Client::ERROR_SERVER, true, true ),
			'rate limited'        => array( Client::ERROR_RATE_LIMITED, true, true ),
			'timeout'             => array( Client::ERROR_TIMEOUT, true, true ),
			'credentials refused' => array( Client::ERROR_AUTH_FAILED, false, true ),
			'request refused'     => array( Client::ERROR_REJECTED, false, false ),
			'odd response'        => array( Client::ERROR_INVALID_RESPONSE, false, false ),
			'not configured'      => array( Client::ERROR_NOT_CONFIGURED, false, false ),
		);
	}

	public function test_missing_credentials_fail_the_submission(): void {
		$this->live();
		$id = $this->enqueue();
		$this->settings->clear();

		$this->assertSame( Queue::RESULT_FAILED, $this->queue()->process( $id ) );
		$this->assertSame( Client::ERROR_NOT_CONFIGURED, $this->store->rows[ $id ]['last_error'] );
		$this->assertSame( 0, $this->requests );
	}

	public function test_a_lead_that_may_already_exist_is_not_sent_again(): void {
		// A 200 without a lead_id is not retryable: the lead may well have been created.
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( $this->response( 200, array( 'something' => 'else' ) ) );

		$this->assertSame( Queue::RESULT_FAILED, $this->queue()->process( $id ) );
		$this->assertSame( Client::ERROR_INVALID_RESPONSE, $this->store->rows[ $id ]['last_error'] );
	}

	public function test_a_row_that_is_gone_or_already_failed_is_skipped(): void {
		$this->live();
		$id = $this->enqueue();
		$this->store->record_attempt( $id, 3, Store::STATUS_FAILED, 'x', self::NOW );

		$this->assertSame( Queue::RESULT_SKIPPED, $this->queue()->process( $id ) );
		$this->assertSame( Queue::RESULT_SKIPPED, $this->queue()->process( 9999 ) );
		$this->assertSame( 0, $this->requests );
	}

	public function test_a_row_with_unreadable_fields_fails_without_a_request(): void {
		$this->live();
		$id                              = $this->enqueue();
		$this->store->rows[ $id ]['fields'] = array();

		$this->assertSame( Queue::RESULT_FAILED, $this->queue()->process( $id ) );
		$this->assertSame( Queue::ERROR_UNREADABLE, $this->store->rows[ $id ]['last_error'] );
		$this->assertSame( 0, $this->requests );
	}

	// ---- process: the ladder -----------------------------------------------------

	public function test_every_retry_is_used_then_the_submission_is_marked_failed(): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( $this->response( 500, array( 'error_message' => 'down' ) ) );

		$results = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$results[] = $this->queue()->process( $id );
		}

		$this->assertSame( array_fill( 0, 4, Queue::RESULT_RETRY ) + array( 4 => Queue::RESULT_FAILED ), $results );
		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
		$this->assertSame( 6, $this->store->rows[ $id ]['attempts'], 'One first try and five retries.' );
		$this->assertSame( Client::ERROR_SERVER, $this->store->rows[ $id ]['last_error'] );
	}

	public function test_the_delays_grow_5_minutes_30_minutes_2_hours_12_hours_24_hours(): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( $this->response( 500, array( 'error_message' => 'down' ) ) );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->queue()->process( $id );
		}

		$this->assertSame(
			array( 300, 1800, 7200, 43200, 86400 ),
			array_map( static fn( int $time ): int => $time - self::NOW, array_column( $this->send_events(), 0 ) )
		);
		$this->assertCount( 5, $this->send_events(), 'The sixth try fails for good and schedules nothing.' );
	}

	public function test_a_retry_in_the_middle_of_the_ladder_can_still_succeed(): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array(
			$this->response( 500, array( 'error_message' => 'down' ) ),
			$this->response( 500, array( 'error_message' => 'down' ) ),
			$this->response( 200, array( 'lead_id' => 42 ) ),
		);

		$this->assertSame( Queue::RESULT_RETRY, $this->queue()->process( $id ) );
		$this->assertSame( Queue::RESULT_RETRY, $this->queue()->process( $id ) );
		$this->assertSame( Queue::RESULT_SENT, $this->queue()->process( $id ) );
		$this->assertSame( array(), $this->store->rows );
	}

	public function test_a_try_is_counted_even_if_php_dies_during_the_request(): void {
		$this->live();
		$id         = $this->enqueue();
		$this->http = array( new \RuntimeException( 'PHP ran out of time' ) );

		try {
			$this->queue()->process( $id );
			$this->fail( 'The simulated crash should have propagated.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'PHP ran out of time', $e->getMessage() );
		}

		$this->assertSame( 2, $this->store->rows[ $id ]['attempts'] );
		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'] );
		$this->assertSame( self::NOW, $this->store->rows[ $id ]['updated'] );
	}

	// ---- delays: demo mode and the filter -------------------------------------------

	public function test_in_demo_mode_every_retry_waits_five_seconds(): void {
		$this->demo( '_500' );
		$id = $this->enqueue();

		$this->queue()->process( $id );
		$this->queue()->process( $id );

		$this->assertSame( array( 5, 5, 5 ), array_map( static fn( int $time ): int => $time - self::NOW, array_column( $this->send_events(), 0 ) ) );
	}

	public function test_demo_mode_keeps_the_same_number_of_retries(): void {
		$this->demo( '_500' );
		$id = $this->enqueue();

		$results = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$results[] = $this->queue()->process( $id );
		}

		$this->assertSame( Queue::RESULT_FAILED, $results[4] );
		$this->assertSame( 6, $this->store->rows[ $id ]['attempts'] );
	}

	public function test_the_delays_can_be_changed_with_a_filter(): void {
		$this->live();
		Filters\expectApplied( 'whatcleads_retry_delays' )->andReturn( array( 60, 120 ) );
		$id         = $this->enqueue();
		$this->http = array( $this->response( 500, array( 'error_message' => 'down' ) ) );

		$results = array( $this->queue()->process( $id ), $this->queue()->process( $id ) );

		$this->assertSame( array( Queue::RESULT_RETRY, Queue::RESULT_FAILED ), $results );
		$this->assertSame( array( 60, 120 ), array_map( static fn( int $time ): int => $time - self::NOW, array_column( $this->send_events(), 0 ) ) );
	}

	/**
	 * @dataProvider provide_bad_delays
	 *
	 * @param mixed $returned What the filter returned.
	 */
	public function test_unusable_filter_results_fall_back_to_the_defaults( $returned ): void {
		$this->live();
		Filters\expectApplied( 'whatcleads_retry_delays' )->andReturn( $returned );

		$this->enqueue();

		$this->assertSame( self::NOW + 300, $this->send_events()[0][0] );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_bad_delays(): array {
		return array(
			'not an array'   => array( 'soon' ),
			'empty'          => array( array() ),
			'zero'           => array( array( 0 ) ),
			'negative'       => array( array( -5, -10 ) ),
			'words'          => array( array( 'a', 'b' ) ),
		);
	}

	public function test_zero_and_negative_delays_are_dropped_but_good_ones_stay(): void {
		$this->live();
		Filters\expectApplied( 'whatcleads_retry_delays' )->andReturn( array( 0, '90', -1, 10.7 ) );

		$this->enqueue();

		$this->assertSame( self::NOW + 90, $this->send_events()[0][0] );
	}

	// ---- sweep -------------------------------------------------------------------

	public function test_sweep_schedules_a_stranded_row_again(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events = array(); // The event was lost.
		$this->store->rows[ $id ]['updated'] = self::NOW - 7200;

		$this->assertSame( 1, $this->queue()->sweep() );

		$this->assertSame( array( array( self::NOW + 300, Queue::HOOK_SEND, array( $id ) ) ), $this->send_events() );
	}

	public function test_sweep_uses_the_delay_that_matches_how_many_tries_were_made(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                        = array();
		$this->store->rows[ $id ]['attempts'] = 3;
		$this->store->rows[ $id ]['updated']  = self::NOW - 7200;

		$this->queue()->sweep();

		$this->assertSame( self::NOW + 7200, $this->send_events()[0][0] );
	}

	public function test_sweep_treats_a_row_that_was_never_tried_as_one_failed_try(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                        = array();
		$this->store->rows[ $id ]['attempts'] = 0;
		$this->store->rows[ $id ]['updated']  = self::NOW - 7200;

		$this->queue()->sweep();

		$this->assertSame( self::NOW + 300, $this->send_events()[0][0] );
	}

	public function test_sweep_does_not_count_a_retry_that_wordpress_refused_to_schedule(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                        = array();
		$this->store->rows[ $id ]['updated'] = self::NOW - 7200;
		$this->schedule_result               = new \WP_Error( 'schedule_failed', 'Could not schedule.' );

		$this->assertSame( 0, $this->queue()->sweep() );
		$this->assertSame( 'pending', $this->store->rows[ $id ]['status'], 'The row stays, and the next sweep tries again.' );
	}

	public function test_sweep_leaves_rows_that_still_have_an_event(): void {
		$this->live();
		$id = $this->enqueue();
		$this->store->rows[ $id ]['updated'] = self::NOW - 7200;

		$this->assertSame( 0, $this->queue()->sweep() );
		$this->assertCount( 1, $this->send_events() );
	}

	public function test_sweep_leaves_rows_touched_a_moment_ago(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events = array();
		$this->store->rows[ $id ]['updated'] = self::NOW - 60;

		$this->assertSame( 0, $this->queue()->sweep() );
		$this->assertSame( array(), $this->send_events() );
	}

	public function test_sweep_marks_a_row_failed_when_no_retry_is_left(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events                        = array();
		$this->store->rows[ $id ]['attempts'] = 6;
		$this->store->rows[ $id ]['updated']  = self::NOW - 7200;

		$this->assertSame( 0, $this->queue()->sweep() );

		$this->assertSame( 'failed', $this->store->rows[ $id ]['status'] );
		$this->assertSame( Queue::ERROR_RETRIES_EXHAUSTED, $this->store->rows[ $id ]['last_error'] );
		$this->assertSame( array(), $this->send_events() );
	}

	public function test_sweep_ignores_failed_rows(): void {
		$this->live();
		$id = $this->enqueue();
		$this->events = array();
		$this->store->record_attempt( $id, 2, Store::STATUS_FAILED, 'x', self::NOW - 7200 );

		$this->assertSame( 0, $this->queue()->sweep() );
		$this->assertSame( array(), $this->send_events() );
	}

	public function test_sweep_removes_rows_past_the_retention_period(): void {
		$this->live();
		$old = $this->enqueue();
		$this->store->rows[ $old ]['created'] = self::NOW - 31 * 86400;
		$this->store->record_attempt( $old, 3, Store::STATUS_FAILED, 'x', self::NOW - 31 * 86400 );
		$new = $this->enqueue();

		$this->queue()->sweep();

		$this->assertSame( array( $new ), array_keys( $this->store->rows ) );
	}

	// ---- clear and unschedule_all ---------------------------------------------------

	public function test_clear_removes_every_row_and_every_retry_event(): void {
		$this->live();
		$this->enqueue();
		$this->enqueue();
		$this->events[] = array( self::NOW + 100, Queue::HOOK_SWEEP, array() );

		$this->queue()->clear();

		$this->assertSame( array(), $this->store->rows );
		$this->assertSame( array(), $this->send_events() );
		$this->assertCount( 1, $this->events, 'The daily sweep stays, it is not tied to any submission.' );
	}

	public function test_a_retry_event_that_outlives_its_row_does_nothing(): void {
		$this->live();
		$id = $this->enqueue();
		$this->queue()->clear();

		$this->assertSame( Queue::RESULT_SKIPPED, $this->queue()->process( $id ) );
		$this->assertSame( 0, $this->requests );
	}

	public function test_unschedule_all_removes_the_retry_events_and_the_sweep(): void {
		$this->live();
		$this->enqueue();
		$this->events[] = array( self::NOW + 100, Queue::HOOK_SWEEP, array() );
		$this->events[] = array( self::NOW + 100, 'some_other_plugins_hook', array() );

		$this->queue()->unschedule_all();

		$this->assertSame( array( 'some_other_plugins_hook' ), array_column( $this->events, 1 ) );
	}

	public function test_unschedule_all_can_be_called_without_a_queue(): void {
		$this->live();
		$this->enqueue();
		$this->events[] = array( self::NOW + 100, Queue::HOOK_SWEEP, array() );

		Queue::unschedule_all();

		$this->assertSame( array(), $this->events );
	}
}