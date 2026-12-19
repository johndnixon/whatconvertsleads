<?php
/**
 * Tests for the public form REST controller.
 *
 * Uses the real Handler, Queue, RateLimiter and Client. Only HTTP, cron,
 * transients and the table are faked, and $_SERVER is set by hand.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Rest;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Rest\SubmissionController;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Handler;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Tests\Unit\Submissions\InMemoryStore;
use WHATCLEADS\Tests\Unit\TestCase;

final class SubmissionControllerTest extends TestCase {

	private const NOW = 1797508800; // 2026-12-17 12:00:00 UTC.

	private InMemoryStore $store;

	private Settings $settings;

	private SubmissionController $controller;

	/**
	 * Decoded form bodies the mocked HTTP layer received.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $sent = array();

	/**
	 * Raw responses to answer with, in order. The last one repeats.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $http = array();

	/**
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * @var array<string, mixed>
	 */
	private array $server_backup = array();

	protected function setUp(): void {
		parent::setUp();

		$this->server_backup = $_SERVER;
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP'] );

		$this->store      = new InMemoryStore();
		$this->settings   = new Settings();
		$this->sent       = array();
		$this->http       = array( $this->response( 200, array( 'lead_id' => 9001 ) ) );
		$this->transients = array();

		Functions\when( 'wp_unslash' )->alias( static fn( $value ) => $value );
		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $value ): string => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) )
		);
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $value ): string => trim( strip_tags( (string) $value ) ) );
		Functions\when( 'esc_url_raw' )->alias(
			static fn( $url, $protocols = null ): string => in_array( strtolower( (string) parse_url( (string) $url, PHP_URL_SCHEME ) ), (array) $protocols, true ) ? (string) $url : ''
		);
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ) {
				parse_str( (string) ( $args['body'] ?? '' ), $body );
				$this->sent[] = $body;

				return count( $this->http ) > 1 ? array_shift( $this->http ) : $this->http[0];
			}
		);

		$this->assertTrue( $this->settings->update( array( 'api_token' => 'token123', 'api_secret' => 'secret456' ) ) );

		$this->controller = new SubmissionController(
			new Handler(
				new Client( $this->settings ),
				new Queue( new Client( $this->settings ), $this->store, $this->settings, self::NOW ),
				new RateLimiter( self::NOW )
			)
		);
	}

	protected function tearDown(): void {
		$_SERVER = $this->server_backup;

		parent::tearDown();
	}

	/**
	 * @param array<string, mixed>|string $body
	 * @return array<string, mixed>
	 */
	private function response( int $status, $body ): array {
		return array(
			'response' => array( 'code' => $status, 'message' => '' ),
			'body'     => is_string( $body ) ? $body : (string) json_encode( $body ),
			'headers'  => array(),
		);
	}

	/**
	 * @param array<string, mixed> $over Values to change.
	 */
	private function request( array $over = array() ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/whatconvertsleads/v1/submissions' );
		foreach (
			array_merge(
				array(
					'name'      => 'Ada Lovelace',
					'email'     => 'ada@example.com',
					'phone'     => '+44 20 7946 0958',
					'message'   => 'Hello there',
					'form_name' => 'Contact page',
					'page_url'  => 'https://example.com/contact/',
				),
				$over
			) as $key => $value
		) {
			$request->set_param( $key, $value );
		}

		return $request;
	}

	/**
	 * @param array<string, mixed> $over Values to change.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function submit( array $over = array(), string $from = '203.0.113.7' ) {
		$_SERVER['REMOTE_ADDR'] = $from;

		return $this->controller->submit( $this->request( $over ) );
	}

	private function assert_error( $result, string $code, int $status ): \WP_Error {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data( $code )['status'] );

		return $result;
	}

	// ---- registration ------------------------------------------------------------

	public function test_register_hooks_the_route_into_rest_api_init(): void {
		Actions\expectAdded( 'rest_api_init' )->once()->with( array( $this->controller, 'register_routes' ) );

		$this->controller->register();
	}

	public function test_the_route_is_a_public_post_in_the_plugins_namespace(): void {
		Functions\expect( 'register_rest_route' )
			->once()
			->andReturnUsing(
				function ( string $namespace, string $route, array $args ): bool {
					$this->assertSame( 'whatconvertsleads/v1', $namespace );
					$this->assertSame( '/submissions', $route );
					$this->assertSame( 'POST', $args['methods'] );
					$this->assertSame( array( $this->controller, 'submit' ), $args['callback'] );
					$this->assertSame( '__return_true', $args['permission_callback'] );

					return true;
				}
			);

		$this->controller->register_routes();
	}

	// ---- success -----------------------------------------------------------------

	public function test_a_good_submission_is_sent_and_answered_with_only_success_and_a_message(): void {
		$result = $this->submit();

		$this->assertSame(
			array(
				'success' => true,
				'message' => 'Thank you. We have received your message.',
			),
			$result
		);
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'ada@example.com', $this->sent[0]['email_address'] );
		$this->assertSame( 'web_form', $this->sent[0]['lead_type'] );
		$this->assertSame( 'false', $this->sent[0]['send_notification'] );
	}

	public function test_a_submission_that_goes_to_the_retry_queue_looks_exactly_the_same(): void {
		$sent = $this->submit();

		$this->http   = array( $this->response( 503, array( 'error' => 'down' ) ) );
		$queued       = $this->submit( array(), '203.0.113.8' );
		$sent_as_json = json_encode( $sent );

		$this->assertSame( $sent_as_json, json_encode( $queued ) );
		$this->assertCount( 1, $this->store->rows, 'It is waiting in the queue.' );
	}

	public function test_a_filled_honeypot_looks_like_success_and_sends_nothing(): void {
		$result = $this->submit( array( 'whatcleads_website' => 'http://spam.example' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), $this->store->rows );
	}

	public function test_a_honeypot_sent_as_a_list_is_still_caught(): void {
		$result = $this->submit( array( 'whatcleads_website' => array( 'x' ) ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $this->sent );
	}

	public function test_only_the_forms_own_fields_reach_the_handler(): void {
		$this->submit(
			array(
				'lead_type'         => 'phone_call',
				'send_notification' => 'true',
				'profile_id'        => '777',
				'ip_address'        => '198.51.100.99',
				'lead_source'       => 'google',
				'additional_fields' => array( 'Evil' => 'yes' ),
			)
		);

		$this->assertCount( 1, $this->sent );
		$body = $this->sent[0];
		$this->assertSame( 'web_form', $body['lead_type'] );
		$this->assertSame( 'false', $body['send_notification'] );
		foreach ( array( 'profile_id', 'ip_address', 'lead_source' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $body );
		}
		$this->assertStringNotContainsString( 'Evil', (string) json_encode( $body ) );
	}

	public function test_the_visitors_address_is_never_sent_to_whatconverts_or_queued(): void {
		$this->submit();
		$this->http = array( $this->response( 503, array( 'error' => 'down' ) ) );
		$this->submit( array(), '203.0.113.8' );

		$everything = json_encode( array( $this->sent, $this->store->rows ) );
		$this->assertStringNotContainsString( '203.0.113', (string) $everything );
	}

	// ---- failures ------------------------------------------------------------------

	public function test_a_bad_email_is_a_400_that_names_the_field(): void {
		$error = $this->assert_error( $this->submit( array( 'email' => 'not-an-email' ) ), 'whatcleads_invalid_submission', 400 );

		$fields = $error->get_error_data( 'whatcleads_invalid_submission' )['fields'];
		$this->assertArrayHasKey( 'email', $fields );
		$this->assertArrayNotHasKey( 'name', $fields );
		$this->assertSame( array(), $this->sent );
	}

	public function test_missing_fields_are_all_named_at_once(): void {
		$request = new \WP_REST_Request( 'POST', '/whatconvertsleads/v1/submissions' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

		$error = $this->controller->submit( $request );

		$this->assert_error( $error, 'whatcleads_invalid_submission', 400 );
		$this->assertEqualsCanonicalizing( array( 'name', 'email' ), array_keys( $error->get_error_data( 'whatcleads_invalid_submission' )['fields'] ) );
	}

	public function test_a_field_sent_as_a_list_is_a_validation_error_not_a_crash(): void {
		$error = $this->submit( array( 'name' => array( 'Ada' ), 'email' => array( 'a@b.co' ) ) );

		$this->assert_error( $error, 'whatcleads_invalid_submission', 400 );
	}

	public function test_when_whatconverts_rejects_the_credentials_the_submission_is_kept_and_the_visitor_sees_success(): void {
		$this->http = array( $this->response( 401, array( 'error' => 'Invalid token secret-hint' ) ) );
		Actions\expectDone( 'whatcleads_submission_error' )->never();

		$result = $this->submit();

		$this->assertTrue( $result['success'] );
		$this->assertStringNotContainsString( 'secret-hint', (string) json_encode( $result ) );
		$this->assertCount( 1, $this->store->rows, 'The admin can fix the credentials, so the submission waits.' );
		$this->assertSame( 'whatcleads_auth_failed', reset( $this->store->rows )['last_error'] );
	}

	public function test_when_whatconverts_refuses_the_request_the_visitor_gets_a_plain_502(): void {
		$this->http = array( $this->response( 400, array( 'error_message' => 'Bad value secret-hint' ) ) );
		Actions\expectDone( 'whatcleads_submission_error' )->once()->with( 'whatcleads_request_rejected' );

		$error = $this->assert_error( $this->submit(), 'whatcleads_submission_failed', 502 );

		$this->assertSame( 'Sorry, your message could not be sent. Please try again later.', $error->get_error_message() );
		$this->assertSame( array( 'status' => 502 ), $error->get_error_data() );
		$this->assertStringNotContainsString( 'secret-hint', $error->get_error_message() );
		$this->assertSame( array(), $this->store->rows, 'Waiting would not help, so it is not queued.' );
	}

	public function test_the_sixth_submission_from_one_address_is_a_429(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( $this->submit()['success'] );
		}

		$this->assert_error( $this->submit(), 'whatcleads_too_many_submissions', 429 );
		$this->assertCount( 5, $this->sent );
	}

	public function test_another_address_has_its_own_allowance(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->submit();
		}

		$this->assertTrue( $this->submit( array(), '203.0.113.99' )['success'] );
	}

	// ---- who is asking ---------------------------------------------------------------

	public function test_forwarding_headers_cannot_be_used_to_dodge_the_limit(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.' . $i;
			$_SERVER['HTTP_CLIENT_IP']       = '10.1.0.' . $i;
			$this->assertTrue( $this->submit()['success'] );
		}

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.200';
		$this->assert_error( $this->submit(), 'whatcleads_too_many_submissions', 429 );
	}

	public function test_an_ipv6_address_is_accepted_as_a_visitor(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->submit( array(), '2001:db8::7' );
		}

		$this->assert_error( $this->submit( array(), '2001:db8::7' ), 'whatcleads_too_many_submissions', 429 );
	}

	/**
	 * @dataProvider unknown_visitors
	 */
	public function test_a_visitor_whose_address_is_unknown_is_not_limited( $remote_addr ): void {
		if ( null === $remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}

		for ( $i = 0; $i < 8; $i++ ) {
			$this->assertTrue( $this->controller->submit( $this->request() )['success'], "Submission $i" );
		}
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public static function unknown_visitors(): array {
		return array(
			'not set'         => array( null ),
			'empty'           => array( '' ),
			'not an address'  => array( 'not-an-ip' ),
			'a list'          => array( array( '203.0.113.7' ) ),
			'with some words' => array( '203.0.113.7 and more' ),
		);
	}

	public function test_a_site_behind_a_proxy_can_supply_the_real_address_with_the_filter(): void {
		Filters\expectApplied( 'whatcleads_client_ip' )->times( 6 )->with( \Mockery::type( 'string' ) )->andReturn( '198.51.100.9' );

		// Six different addresses as far as the web server is concerned, one visitor in truth.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( $this->submit( array(), '10.0.0.' . $i )['success'] );
		}

		$this->assert_error( $this->submit( array(), '10.0.0.77' ), 'whatcleads_too_many_submissions', 429 );
	}

	public function test_the_filter_is_given_the_web_servers_address(): void {
		Filters\expectApplied( 'whatcleads_client_ip' )->once()->with( '203.0.113.7' )->andReturn( '203.0.113.7' );

		$this->submit();
	}

	public function test_a_filter_that_returns_something_unusable_falls_back_to_the_address(): void {
		Filters\expectApplied( 'whatcleads_client_ip' )->times( 7 )->andReturn( 42 );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->submit();
		}

		$this->assert_error( $this->submit(), 'whatcleads_too_many_submissions', 429 );
		$this->assertTrue( $this->submit( array(), '203.0.113.50' )['success'], 'Still keyed by address, not shared.' );
	}

	// ---- what the visitor may see -------------------------------------------------

	public function test_an_error_never_carries_more_than_its_status_and_fields(): void {
		$method = new \ReflectionMethod( SubmissionController::class, 'to_rest_error' );
		$method->setAccessible( true );

		$leaky = new \WP_Error(
			'whatcleads_submission_failed',
			'Plain message',
			array(
				'status'  => 502,
				'secret'  => 'token123',
				'fields'  => array( 'email' => 'Bad email' ),
				'api_say' => 'internal detail',
			)
		);

		$clean = $method->invoke( $this->controller, $leaky );

		$this->assertSame( array( 'status' => 502, 'fields' => array( 'email' => 'Bad email' ) ), $clean->get_error_data() );
	}

	public function test_an_error_with_no_status_becomes_a_500(): void {
		$method = new \ReflectionMethod( SubmissionController::class, 'to_rest_error' );
		$method->setAccessible( true );

		$clean = $method->invoke( $this->controller, new \WP_Error( 'x', 'Message' ) );

		$this->assertSame( array( 'status' => 500 ), $clean->get_error_data() );
	}
}