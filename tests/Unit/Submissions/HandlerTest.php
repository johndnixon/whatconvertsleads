<?php
/**
 * Tests for the shared submit handler.
 *
 * The real Client, Queue, RateLimiter and Fields are used. Only the HTTP
 * request, WordPress's cron and transient functions are faked, and the retry
 * queue's rows live in an InMemoryStore.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Submissions;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Handler;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Submissions\Handler
 */
final class HandlerTest extends TestCase {

	private const NOW     = 1797000000;
	private const VISITOR = '203.0.113.7';

	private InMemoryStore $store;

	private Settings $settings;

	/**
	 * Bodies of the requests sent to WhatConverts, as arrays.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $sent = array();

	/**
	 * What wp_remote_request() returns. The last entry repeats.
	 *
	 * @var array<int, mixed>
	 */
	private array $http = array();

	/**
	 * Scheduled cron events: array( time, hook, args ).
	 *
	 * @var array<int, array{0: int, 1: string, 2: array<int, mixed>}>
	 */
	private array $events = array();

	/**
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->store    = new InMemoryStore();
		$this->settings = new Settings();

		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $value ): string => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) )
		);
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $value ): string => trim( strip_tags( (string) $value ) ) );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url, $protocols = null ): string {
				return in_array( strtolower( (string) parse_url( (string) $url, PHP_URL_SCHEME ) ), (array) $protocols, true ) ? (string) $url : '';
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $time, string $hook, array $args = array() ): bool {
				$this->events[] = array( $time, $hook, $args );

				return true;
			}
		);
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ) {
				parse_str( (string) ( $args['body'] ?? '' ), $body );
				$this->sent[] = $body;

				return count( $this->http ) > 1 ? array_shift( $this->http ) : ( $this->http[0] ?? $this->response( 200, array( 'lead_id' => 9001 ) ) );
			}
		);

		$this->assertTrue( $this->settings->update( array( 'api_token' => 'token123', 'api_secret' => 'secret456' ) ) );
	}

	private function handler(): Handler {
		return new Handler(
			new Client( $this->settings ),
			new Queue( new Client( $this->settings ), $this->store, $this->settings, self::NOW ),
			new RateLimiter( self::NOW )
		);
	}

	/**
	 * @param array<string, mixed> $over Values to change.
	 * @return array<string, mixed>
	 */
	private function input( array $over = array() ): array {
		return array_merge(
			array(
				'name'      => 'Ada Lovelace',
				'email'     => 'ada@example.com',
				'phone'     => '+44 20 7946 0958',
				'message'   => 'Hello there',
				'form_name' => 'Contact page',
				'page_url'  => 'https://example.com/contact/',
			),
			$over
		);
	}

	/**
	 * @param array<string, mixed>|string $body
	 * @return array<string, mixed>
	 */
	private function response( int $status, $body ): array {
		return array(
			'response' => array( 'code' => $status, 'message' => '' ),
			// Plain json_encode: data providers call this before WordPress is faked.
			'body'     => is_string( $body ) ? $body : (string) json_encode( $body ),
			'headers'  => array(),
		);
	}

	private function submit( array $input = null, string $visitor = self::VISITOR ) {
		return $this->handler()->submit( $input ?? $this->input(), $visitor );
	}

	private function assert_error( $result, string $code, int $status ): \WP_Error {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );

		return $result;
	}

	// ---- success -----------------------------------------------------------------

	public function test_a_valid_submission_is_sent_and_reported_as_sent(): void {
		$result = $this->submit();

		$this->assertSame( Handler::STATUS_SENT, $result['status'] );
		$this->assertSame( array(), $this->store->rows );
		$this->assertSame( array(), $this->events );
	}

	public function test_the_lead_sent_has_the_documented_fields(): void {
		$this->submit();

		$this->assertCount( 1, $this->sent );
		$lead = $this->sent[0];
		$this->assertSame( 'web_form', $lead['lead_type'] );
		$this->assertSame( 'false', $lead['send_notification'] );
		$this->assertSame( 'ada@example.com', $lead['email_address'] );
		$this->assertSame( '+442079460958', $lead['phone_number'] );
		$this->assertSame( 'Contact page', $lead['form_name'] );
		$this->assertSame( 'https://example.com/contact/', $lead['lead_url'] );
		$this->assertSame( array( 'Name' => 'Ada Lovelace', 'Message' => 'Hello there' ), $lead['additional_fields'] );
	}

	public function test_success_does_not_fire_the_error_action(): void {
		Actions\expectDone( 'whatcleads_submission_error' )->never();

		$this->submit();
	}

	// ---- honeypot ----------------------------------------------------------------

	public function test_a_filled_honeypot_looks_like_success_but_does_nothing(): void {
		$result = $this->submit( $this->input( array( 'whatcleads_website' => 'http://spam.example' ) ) );

		$this->assertSame( Handler::STATUS_SENT, $result['status'] );
		$this->assertSame( array(), $this->sent, 'Nothing is sent.' );
		$this->assertSame( array(), $this->store->rows, 'Nothing is queued.' );
		$this->assertSame( array(), $this->transients, 'It is not even counted.' );
	}

	public function test_a_honeypot_answer_is_the_same_as_a_real_one(): void {
		$real = $this->submit();
		$bot  = $this->submit( $this->input( array( 'whatcleads_website' => 'x' ) ) );

		$this->assertSame( $real, $bot );
	}

	/**
	 * @dataProvider provide_filled_traps
	 *
	 * @param mixed $value The honeypot value.
	 */
	public function test_anything_in_the_honeypot_counts_as_spam( $value ): void {
		$this->submit( $this->input( array( 'whatcleads_website' => $value ) ) );

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_filled_traps(): array {
		return array(
			'text'         => array( 'hello' ),
			'zero'         => array( '0' ),
			'a list'       => array( array( 'x' ) ),
			'true'         => array( true ),
			'a number'     => array( 7 ),
			'padded'       => array( '  x  ' ),
		);
	}

	/**
	 * @dataProvider provide_empty_traps
	 *
	 * @param mixed $value The honeypot value.
	 */
	public function test_an_empty_honeypot_is_a_real_submission( $value ): void {
		$this->submit( $this->input( array( 'whatcleads_website' => $value ) ) );

		$this->assertCount( 1, $this->sent );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_empty_traps(): array {
		return array(
			'empty text' => array( '' ),
			'spaces'     => array( '   ' ),
			'false'      => array( false ),
			'null'       => array( null ),
		);
	}

	public function test_bots_are_not_stopped_by_the_rate_limit_message(): void {
		// A bot that fills the honeypot must never get a "too many" answer that tells it something.
		for ( $i = 0; $i < 20; $i++ ) {
			$result = $this->submit( $this->input( array( 'whatcleads_website' => 'x' ) ) );
			$this->assertSame( Handler::STATUS_SENT, $result['status'] );
		}
	}

	// ---- rate limit --------------------------------------------------------------

	public function test_the_sixth_submission_in_the_window_is_refused(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertIsArray( $this->submit() );
		}

		$error = $this->assert_error( $this->submit(), Handler::ERROR_TOO_MANY, 429 );

		$this->assertStringContainsString( 'wait a few minutes', $error->get_error_message() );
		$this->assertCount( 5, $this->sent );
	}

	public function test_invalid_submissions_count_towards_the_limit(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assert_error( $this->submit( $this->input( array( 'email' => 'nope' ) ) ), \WHATCLEADS\Submissions\Fields::ERROR_INVALID, 400 );
		}

		$this->assert_error( $this->submit(), Handler::ERROR_TOO_MANY, 429 );
	}

	public function test_another_visitor_is_not_affected(): void {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->submit();
		}

		$this->assertIsArray( $this->submit( null, '203.0.113.99' ) );
	}

	public function test_an_unknown_visitor_is_never_limited(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertIsArray( $this->submit( null, '' ) );
		}
	}

	// ---- validation --------------------------------------------------------------

	public function test_invalid_input_is_reported_by_field_and_nothing_is_sent(): void {
		$error = $this->assert_error( $this->submit( $this->input( array( 'name' => '', 'email' => 'nope' ) ) ), \WHATCLEADS\Submissions\Fields::ERROR_INVALID, 400 );

		$this->assertSame( array( 'name', 'email' ), array_keys( $error->get_error_data()['fields'] ) );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), $this->store->rows );
	}

	public function test_a_validation_problem_does_not_fire_the_error_action(): void {
		Actions\expectDone( 'whatcleads_submission_error' )->never();

		$this->submit( $this->input( array( 'email' => '' ) ) );
	}

	// ---- temporary failures: queued ------------------------------------------------

	/**
	 * @dataProvider provide_temporary_failures
	 *
	 * @param mixed  $http The HTTP result.
	 * @param string $code The error code the client gives it.
	 */
	public function test_a_temporary_failure_is_queued_and_the_visitor_is_told_it_worked( $http, string $code ): void {
		$this->http = array( $http );
		Actions\expectDone( 'whatcleads_submission_error' )->never();

		$result = $this->submit();

		$this->assertSame( Handler::STATUS_QUEUED, $result['status'] );
		$this->assertCount( 1, $this->store->rows );
		$row = reset( $this->store->rows );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( $code, $row['last_error'] );
		$this->assertSame( 1, $row['attempts'] );
		$this->assertSame( 'ada@example.com', $row['fields']['email_address'] );
		$this->assertSame( array( array( self::NOW + 300, Queue::HOOK_SEND, array( 1 ) ) ), $this->events );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_temporary_failures(): array {
		return array(
			'server error' => array( $this->response( 500, array( 'error_message' => 'x' ) ), Client::ERROR_SERVER ),
			'rate limited' => array( $this->response( 429, array( 'error_message' => 'x' ) ), Client::ERROR_RATE_LIMITED ),
			'timeout'      => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds' ), Client::ERROR_TIMEOUT ),
			'no connection' => array( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ), Client::ERROR_CONNECTION ),
		);
	}

	public function test_the_visitor_sees_the_same_message_whether_sent_or_queued(): void {
		$sent = $this->submit();

		$this->http = array( $this->response( 500, array( 'error_message' => 'x' ) ) );
		$queued = $this->submit();

		$this->assertSame( Handler::STATUS_QUEUED, $queued['status'] );
		$this->assertSame( $sent['message'], $queued['message'] );
		$this->assertStringNotContainsString( 'queue', strtolower( $queued['message'] ) );
		$this->assertStringNotContainsString( 'retry', strtolower( $queued['message'] ) );
	}

	// ---- rejected credentials: the admin can fix them, so the submission is kept ------------

	public function test_rejected_credentials_keep_the_submission_and_the_visitor_is_told_it_worked(): void {
		$this->http = array( $this->response( 401, array( 'error_message' => 'INTERNAL DETAIL token=abc' ) ) );
		Actions\expectDone( 'whatcleads_submission_error' )->never();

		$result = $this->submit();

		$this->assertSame( Handler::STATUS_QUEUED, $result['status'] );
		$this->assertCount( 1, $this->store->rows );
		$row = reset( $this->store->rows );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( Client::ERROR_AUTH_FAILED, $row['last_error'] );
		$this->assertSame( 'ada@example.com', $row['fields']['email_address'] );
		$this->assertSame( array( array( self::NOW + 300, Queue::HOOK_SEND, array( 1 ) ) ), $this->events );
		$this->assertStringNotContainsString( 'INTERNAL', (string) wp_json_encode( $result ) );
	}

	public function test_the_visitor_cannot_tell_rejected_credentials_from_a_sent_lead(): void {
		$this->http = array( $this->response( 200, array( 'lead_id' => 5001 ) ) );
		$sent       = $this->submit();

		$this->http = array( $this->response( 401, array( 'error_message' => 'x' ) ) );
		$held       = $this->submit( null, '203.0.113.50' );

		$this->assertSame( $sent['message'], $held['message'] );
	}

	// ---- failures waiting cannot fix ---------------------------------------------------

	/**
	 * @dataProvider provide_permanent_failures
	 *
	 * @param int    $status HTTP status from WhatConverts.
	 * @param string $code   The error code the client gives it.
	 */
	public function test_a_failure_waiting_cannot_fix_gives_a_plain_error_and_is_not_queued( int $status, string $code ): void {
		$this->http = array( $this->response( $status, array( 'error_message' => 'INTERNAL DETAIL token=abc' ) ) );
		Actions\expectDone( 'whatcleads_submission_error' )->once()->with( $code );

		$error = $this->assert_error( $this->submit(), Handler::ERROR_FAILED, 502 );

		$this->assertSame( array(), $this->store->rows );
		$this->assertSame( array(), $this->events );
		$this->assertStringNotContainsString( 'INTERNAL', $error->get_error_message() );
		$this->assertStringNotContainsString( 'INTERNAL', (string) wp_json_encode( $error->get_error_data() ) );
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_permanent_failures(): array {
		return array(
			'request refused' => array( 400, Client::ERROR_REJECTED ),
		);
	}

	public function test_missing_credentials_give_a_plain_error_without_a_request(): void {
		$this->settings->clear();
		Actions\expectDone( 'whatcleads_submission_error' )->once()->with( Client::ERROR_NOT_CONFIGURED );

		$this->assert_error( $this->submit(), Handler::ERROR_FAILED, 502 );

		$this->assertSame( array(), $this->sent );
	}

	public function test_a_lead_that_may_already_exist_is_not_queued(): void {
		// 200 without a lead_id: WhatConverts may have created it. A retry could duplicate it.
		$this->http = array( $this->response( 200, array( 'unexpected' => true ) ) );
		Actions\expectDone( 'whatcleads_submission_error' )->once()->with( Client::ERROR_INVALID_RESPONSE );

		$this->assert_error( $this->submit(), Handler::ERROR_FAILED, 502 );

		$this->assertSame( array(), $this->store->rows );
	}

	public function test_if_the_queue_cannot_store_it_the_visitor_gets_an_error(): void {
		$this->http                = array( $this->response( 500, array( 'error_message' => 'x' ) ) );
		$this->store->insert_fails = true;
		Actions\expectDone( 'whatcleads_submission_error' )->once()->with( Queue::ERROR_QUEUE_FAILED );

		$this->assert_error( $this->submit(), Handler::ERROR_FAILED, 500 );
	}

	// ---- demo mode ------------------------------------------------------------------

	public function test_demo_mode_accepts_the_submission_without_the_network(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything' ) ) );
		Functions\expect( 'wp_remote_request' )->never();

		$this->assertSame( Handler::STATUS_SENT, $this->submit()['status'] );
	}

	public function test_a_demo_server_error_queues_the_submission_with_a_five_second_retry(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN . '_500', 'api_secret' => 'anything' ) ) );

		$this->assertSame( Handler::STATUS_QUEUED, $this->submit()['status'] );
		$this->assertSame( self::NOW + 5, $this->events[0][0] );
	}

	public function test_a_demo_rejection_is_kept_with_a_five_second_retry(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN . '_401', 'api_secret' => 'anything' ) ) );

		$this->assertSame( Handler::STATUS_QUEUED, $this->submit()['status'] );
		$this->assertSame( self::NOW + 5, $this->events[0][0] );
	}

	public function test_a_demo_refused_request_gives_the_plain_error(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN . '_400', 'api_secret' => 'anything' ) ) );

		$this->assert_error( $this->submit(), Handler::ERROR_FAILED, 502 );
	}
}