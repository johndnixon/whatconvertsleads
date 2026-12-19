<?php

/**
 * Tests for the WhatConverts API client.
 *
 * The HTTP layer is mocked: wp_remote_request() is replaced, so no test makes a
 * real request. Demo mode is tested with the real DemoResponder and sample data.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class ClientTest extends TestCase
{

	private const TOKEN  = 'tok123';
	private const SECRET = 's3cr3t-value-1234';

	/**
	 * Requests the mocked HTTP layer received.
	 *
	 * @var array<int, array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	private int $now;

	protected function setUp(): void
	{
		parent::setUp();

		$this->requests = array();
		$this->now      = gmmktime(12, 0, 0, 12, 17, 2026);
	}

	// ---------------------------------------------------------------------
	// Requests we send
	// ---------------------------------------------------------------------

	public function test_requests_fail_before_sending_when_there_are_no_credentials(): void
	{
		$this->http_never_called();

		$result = $this->client('')->test_connection();

		$this->assert_failure($result, Client::ERROR_NOT_CONFIGURED, false);
	}

	public function test_get_request_is_authenticated_and_never_follows_redirects(): void
	{
		$this->http_responds_with($this->response(200, array('leads' => array())));

		$this->client()->get_leads(array('leads_per_page' => 5));

		$request = $this->requests[0];
		$this->assertSame(WHATCLEADS_API_BASE_URL . 'leads?leads_per_page=5', $request['url']);
		$this->assertSame('GET', $request['args']['method']);
		$this->assertSame(15, $request['args']['timeout']);
		$this->assertSame(0, $request['args']['redirection']);
		$this->assertSame('Basic ' . base64_encode(self::TOKEN . ':' . self::SECRET), $request['args']['headers']['Authorization']);
		$this->assertSame('application/json', $request['args']['headers']['Accept']);
		$this->assertSame('WhatConvertsLeadConnector/' . WHATCLEADS_VERSION, $request['args']['user-agent']);
		$this->assertArrayNotHasKey('body', $request['args']);
	}

	public function test_query_values_are_sent_as_strings_and_empty_ones_are_dropped(): void
	{
		$this->http_responds_with($this->response(200, array('leads' => array())));

		$this->client()->get_leads(
			array(
				'leads_per_page' => 1,
				'start_date'     => '2026-12-10',
				'spam'           => false,
				'duplicate'      => true,
				'order'          => null,
				'lead_type'      => '',
			)
		);

		$this->assertSame(
			WHATCLEADS_API_BASE_URL . 'leads?leads_per_page=1&start_date=2026-12-10&spam=false&duplicate=true',
			$this->requests[0]['url']
		);
	}

	public function test_connection_test_asks_for_a_single_lead(): void
	{
		$this->http_responds_with($this->response(200, array('leads' => array())));

		$this->assertTrue($this->client()->test_connection());
		$this->assertSame(WHATCLEADS_API_BASE_URL . 'leads?leads_per_page=1', $this->requests[0]['url']);
	}

	public function test_create_lead_posts_a_form_encoded_body_not_json(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 555)));

		$result = $this->client()->create_lead(
			array(
				'email_address'     => 'a b@example.com',
				'phone_number'      => '+442079460018',
				'additional_fields' => array(
					'Name'    => 'Zoë Ünal',
					'Message' => "Hi & bye\nline 2",
				),
			)
		);

		$request = $this->requests[0];
		parse_str($request['args']['body'], $sent);

		$this->assertSame(555, $result['lead_id']);
		$this->assertSame('POST', $request['args']['method']);
		$this->assertSame(WHATCLEADS_API_BASE_URL . 'leads', $request['url']);
		$this->assertSame('application/x-www-form-urlencoded; charset=utf-8', $request['args']['headers']['Content-Type']);

		// The bracket syntax the API expects, and values that survive a round trip.
		$this->assertStringContainsString('additional_fields%5BMessage%5D=', $request['args']['body']);
		$this->assertSame('a b@example.com', $sent['email_address']);
		$this->assertSame('Zoë Ünal', $sent['additional_fields']['Name']);
		$this->assertSame("Hi & bye\nline 2", $sent['additional_fields']['Message']);
	}

	public function test_create_lead_fills_in_the_two_fields_the_api_requires(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		$this->client()->create_lead(array('email_address' => 'a@example.com'));

		parse_str($this->requests[0]['args']['body'], $sent);

		// "false" as text: PHP would otherwise encode a boolean false as 0.
		$this->assertSame('web_form', $sent['lead_type']);
		$this->assertSame('false', $sent['send_notification']);
	}

	public function test_create_lead_lets_the_caller_override_the_defaults(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		$this->client()->create_lead(
			array(
				'lead_type'         => 'phone_call',
				'send_notification' => true,
			)
		);

		parse_str($this->requests[0]['args']['body'], $sent);

		$this->assertSame('phone_call', $sent['lead_type']);
		$this->assertSame('true', $sent['send_notification']);
	}

	public function test_create_lead_reads_the_lead_id_from_the_full_lead_the_documentation_shows(): void
	{
		// The "Create New Lead" page lists only lead_id in its response table, but its example
		// response is a whole lead. Both must work.
		$this->http_responds_with(
			$this->response(
				200,
				array(
					'account_id'       => 13744,
					'profile_id'       => 42167,
					'lead_id'          => 148099,
					'lead_type'        => 'Phone Call',
					'date_created'     => '2016-01-25T16:21:22Z',
					'additional_fields' => array('Contact Person' => 'Jeremy Helms'),
					'customer_journey' => array(array('type' => 'lead', 'lead_id' => 148099)),
				)
			)
		);

		$result = $this->client()->create_lead(array('email_address' => 'a@example.com'));

		$this->assertIsArray($result);
		$this->assertSame(148099, (int) $result['lead_id']);
	}

	// ---------------------------------------------------------------------
	// Hooks for other developers
	// ---------------------------------------------------------------------

	public function test_the_payload_filter_sees_the_whole_payload_defaults_included(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		Filters\expectApplied('whatcleads_lead_payload')
			->once()
			->with(
				\Mockery::on(
					static fn($fields): bool => is_array($fields)
						&& 'web_form' === $fields['lead_type']
						&& false === $fields['send_notification']
						&& 'a@example.com' === $fields['email_address']
				)
			)
			->andReturnUsing(static fn($fields) => $fields);

		$this->client()->create_lead(array('email_address' => 'a@example.com'));
	}

	public function test_what_the_payload_filter_returns_is_what_is_sent(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		Filters\expectApplied('whatcleads_lead_payload')
			->once()
			->andReturnUsing(
				static function (array $fields): array {
					$fields['form_name']                           = 'Renamed';
					$fields['additional_fields']['Campaign']       = 'winter';
					unset($fields['phone_number']);

					return $fields;
				}
			);

		$this->client()->create_lead(
			array(
				'email_address'     => 'a@example.com',
				'phone_number'      => '+442079460018',
				'form_name'         => 'Original',
				'additional_fields' => array('Name' => 'Ann'),
			)
		);

		parse_str($this->requests[0]['args']['body'], $sent);

		$this->assertSame('Renamed', $sent['form_name']);
		$this->assertSame(array('Name' => 'Ann', 'Campaign' => 'winter'), $sent['additional_fields']);
		$this->assertArrayNotHasKey('phone_number', $sent);
		$this->assertSame('a@example.com', $sent['email_address']);
	}

	public function test_a_payload_filter_that_does_not_return_an_array_is_ignored(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		Filters\expectApplied('whatcleads_lead_payload')->once()->andReturn('oops');

		$result = $this->client()->create_lead(array('email_address' => 'a@example.com'));

		parse_str($this->requests[0]['args']['body'], $sent);
		$this->assertSame('a@example.com', $sent['email_address']);
		$this->assertSame(1, $result['lead_id']);
	}

	public function test_a_payload_filter_that_throws_is_ignored_and_the_lead_goes_out_unchanged(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		Filters\expectApplied('whatcleads_lead_payload')
			->once()
			->andReturnUsing(
				static function () {
					throw new \RuntimeException('a bug in someone else\'s code');
				}
			);

		$result = $this->client()->create_lead(array('email_address' => 'a@example.com'));

		parse_str($this->requests[0]['args']['body'], $sent);
		$this->assertSame('a@example.com', $sent['email_address']);
		$this->assertSame(1, $result['lead_id']);
	}

	public function test_the_payload_filter_also_runs_in_demo_mode(): void
	{
		$this->http_never_called();

		Filters\expectApplied('whatcleads_lead_payload')->once()->andReturnUsing(static fn($fields) => $fields);

		$result = $this->client(Settings::DEMO_TOKEN, 'anything')->create_lead(array('email_address' => 'a@example.com'));

		$this->assertIsArray($result);
	}

	public function test_the_lead_created_action_carries_the_id_the_payload_that_was_sent_and_demo_mode(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 555)));

		Filters\expectApplied('whatcleads_lead_payload')
			->once()
			->andReturnUsing(
				static function (array $fields): array {
					$fields['form_name'] = 'Changed by a filter';

					return $fields;
				}
			);

		Actions\expectDone('whatcleads_lead_created')
			->once()
			->with(
				555,
				\Mockery::on(static fn($fields): bool => is_array($fields) && 'Changed by a filter' === $fields['form_name'] && 'a@example.com' === $fields['email_address']),
				false
			);

		$this->client()->create_lead(array('email_address' => 'a@example.com'));
	}

	public function test_the_lead_created_action_says_when_it_is_demo_mode(): void
	{
		$this->http_never_called();

		Actions\expectDone('whatcleads_lead_created')->once()->with(\Mockery::type('int'), \Mockery::type('array'), true);

		$this->client(Settings::DEMO_TOKEN, 'anything')->create_lead(array('email_address' => 'a@example.com'));
	}

	public function test_the_lead_created_action_does_not_fire_when_the_lead_was_not_accepted(): void
	{
		$this->http_responds_with($this->response(500, array('error_message' => 'Boom')));

		Actions\expectDone('whatcleads_lead_created')->never();

		$result = $this->client()->create_lead(array('email_address' => 'a@example.com'));

		$this->assertInstanceOf(\WP_Error::class, $result);
	}

	public function test_a_listener_that_throws_does_not_turn_a_created_lead_into_a_failure(): void
	{
		// An error here would make the queue send the same lead a second time.
		$this->http_responds_with($this->response(200, array('lead_id' => 777)));

		$fired = 0;
		Functions\when('do_action')->alias(
			static function (string $hook) use (&$fired): void {
				if ('whatcleads_lead_created' === $hook) {
					++$fired;

					throw new \RuntimeException('a bug in someone else\'s code');
				}
			}
		);

		$result = $this->client()->create_lead(array('email_address' => 'a@example.com'));

		$this->assertSame(1, $fired, 'The listener really ran.');
		$this->assertIsArray($result);
		$this->assertSame(777, $result['lead_id']);
	}

	public function test_the_secret_never_appears_in_the_url_or_body(): void
	{
		$this->http_responds_with($this->response(200, array('lead_id' => 1)));

		$this->client()->create_lead(array('email_address' => 'a@example.com'));

		$this->assertStringNotContainsString(self::SECRET, $this->requests[0]['url']);
		$this->assertStringNotContainsString(self::SECRET, $this->requests[0]['args']['body']);
	}

	// ---------------------------------------------------------------------
	// How responses are classified
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider http_error_provider
	 *
	 * @param int                 $status    HTTP status of the response.
	 * @param array<string,mixed>|string $body      Response body.
	 * @param string              $code      Expected error code.
	 * @param bool                $retryable Whether a retry could help.
	 * @param string              $contains  Text the admin message should include.
	 */
	public function test_http_errors_are_classified(int $status, $body, string $code, bool $retryable, string $contains): void
	{
		$this->http_responds_with($this->response($status, $body));

		$error = $this->assert_failure($this->client()->get_leads(), $code, $retryable);

		$this->assertStringContainsString($contains, $error->get_error_message());
		$this->assertStringNotContainsString(self::SECRET, $error->get_error_message());
		$this->assertSame($status, $error->get_error_data()['status']);
	}

	/**
	 * @return array<string, array{int, array<string,mixed>|string, string, bool, string}>
	 */
	public static function http_error_provider(): array
	{
		return array(
			'401 bad credentials'      => array(401, array('error_message' => 'Authentication not provided.'), Client::ERROR_AUTH_FAILED, false, 'Authentication not provided.'),
			'429 rate limited'         => array(429, array('error_message' => 'Slow down'), Client::ERROR_RATE_LIMITED, true, 'Slow down'),
			'500 server error'         => array(500, array('error_message' => 'Boom'), Client::ERROR_SERVER, true, 'Boom'),
			'503 with no body'         => array(503, '', Client::ERROR_SERVER, true, 'HTTP 503'),
			'400 rejected'             => array(400, array('error_message' => 'The email_address parameter is not a valid email address.'), Client::ERROR_REJECTED, false, 'not a valid email address'),
			'404 rejected'             => array(404, array('error_message' => 'Not found'), Client::ERROR_REJECTED, false, 'Not found'),
			'redirect is not followed' => array(302, '', Client::ERROR_REJECTED, false, 'HTTP 302'),
			'error with an HTML body'  => array(422, '<html>nope</html>', Client::ERROR_REJECTED, false, 'HTTP 422'),
		);
	}

	public function test_the_api_message_is_cleaned_and_shortened_before_it_is_shown(): void
	{
		$this->http_responds_with($this->response(401, array('error_message' => '<b>Bad</b> ' . str_repeat('x', 500))));

		$error = $this->assert_failure($this->client()->get_leads(), Client::ERROR_AUTH_FAILED, false);
		$shown = $error->get_error_data()['api_message'];

		$this->assertStringNotContainsString('<b>', $shown);
		$this->assertSame(296, substr_count($shown, 'x')); // 300 characters including "Bad ".
		$this->assertStringEndsWith('…', $shown);
	}

	/**
	 * @dataProvider unreadable_success_provider
	 *
	 * @param string $body Body of a 200 response.
	 */
	public function test_a_successful_response_that_cannot_be_read_is_not_retryable(string $body): void
	{
		$this->http_responds_with($this->response(200, $body));

		$this->assert_failure($this->client()->get_leads(), Client::ERROR_INVALID_RESPONSE, false);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unreadable_success_provider(): array
	{
		return array(
			'not JSON'        => array('<html>'),
			'JSON scalar'     => array('"ok"'),
			'no leads array'  => array('{"page_number":1}'),
			'leads not array' => array('{"leads":"none"}'),
		);
	}

	public function test_a_created_lead_without_an_id_is_not_retryable_to_avoid_duplicates(): void
	{
		$this->http_responds_with($this->response(200, array('ok' => true)));

		$this->assert_failure($this->client()->create_lead(array('email_address' => 'a@example.com')), Client::ERROR_INVALID_RESPONSE, false);
	}

	/**
	 * @dataProvider transport_failure_provider
	 *
	 * @param string $wordpress_message Message WordPress reports.
	 * @param string $code              Expected error code.
	 * @param string $contains          Text the admin message should include.
	 */
	public function test_failures_before_any_response_are_temporary(string $wordpress_message, string $code, string $contains): void
	{
		$this->http_responds_with(new \WP_Error('http_request_failed', $wordpress_message));

		$error = $this->assert_failure($this->client()->get_leads(), $code, true);

		$this->assertStringContainsString($contains, $error->get_error_message());
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function transport_failure_provider(): array
	{
		return array(
			'cURL timeout'   => array('cURL error 28: Operation timed out after 15001 milliseconds', Client::ERROR_TIMEOUT, 'timed out'),
			'timeout wording' => array('Connection timed out after 15000 milliseconds', Client::ERROR_TIMEOUT, 'timed out'),
			'DNS failure'    => array('cURL error 6: Could not resolve host: app.whatconverts.com', Client::ERROR_CONNECTION, 'Could not resolve host'),
			'refused'        => array('cURL error 7: Failed to connect', Client::ERROR_CONNECTION, 'Failed to connect'),
		);
	}

	public function test_errors_from_elsewhere_are_not_assumed_retryable(): void
	{
		$this->assertFalse(Client::is_retryable(new \WP_Error('something_else', 'No data attached')));
	}

	// ---------------------------------------------------------------------
	// Base URL
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider valid_base_url_provider
	 *
	 * @param string $filtered Value the filter returns.
	 * @param string $expected Expected request URL.
	 */
	public function test_the_base_url_can_be_changed_with_a_filter(string $filtered, string $expected): void
	{
		Filters\expectApplied('whatcleads_api_base_url')->once()->with(WHATCLEADS_API_BASE_URL)->andReturn($filtered);
		$this->http_responds_with($this->response(200, array('leads' => array())));

		$this->client()->get_leads();

		$this->assertSame($expected, $this->requests[0]['url']);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function valid_base_url_provider(): array
	{
		return array(
			'with trailing slash'    => array('https://mock.example.test/wc/v1/', 'https://mock.example.test/wc/v1/leads'),
			'without trailing slash' => array('https://mock.example.test/wc/v1', 'https://mock.example.test/wc/v1/leads'),
			'surrounding spaces'     => array('  https://mock.example.test/v1/  ', 'https://mock.example.test/v1/leads'),
		);
	}

	/**
	 * @dataProvider invalid_base_url_provider
	 *
	 * @param mixed $filtered Value the filter returns.
	 */
	public function test_a_base_url_that_is_not_https_is_rejected_before_any_request($filtered): void
	{
		Filters\expectApplied('whatcleads_api_base_url')->once()->andReturn($filtered);
		$this->http_never_called();

		$this->assert_failure($this->client()->get_leads(), Client::ERROR_INVALID_BASE_URL, false);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalid_base_url_provider(): array
	{
		return array(
			'plain http'    => array('http://insecure.example.com/'),
			'ftp'           => array('ftp://files.example.com/'),
			'not a URL'     => array('not a url'),
			'empty'         => array(''),
			'null'          => array(null),
			'array'         => array(array('https://example.com')),
		);
	}

	// ---------------------------------------------------------------------
	// Demo mode
	// ---------------------------------------------------------------------

	public function test_demo_mode_never_touches_the_network_or_the_base_url(): void
	{
		$this->http_never_called();
		Filters\expectApplied('whatcleads_api_base_url')->never();

		$result = $this->client(Settings::DEMO_TOKEN, 'anything')->get_leads(
			array(
				'start_date' => '2026-12-10',
				'end_date'   => '2026-12-17',
			)
		);

		$this->assertIsArray($result);
		$this->assertGreaterThan(0, $result['total_leads']);
		$this->assertLessThanOrEqual(25, count($result['leads']));
	}

	public function test_demo_mode_connection_test_and_lead_creation_succeed(): void
	{
		$client = $this->client(Settings::DEMO_TOKEN, 'anything');

		$this->assertTrue($client->test_connection());

		$created = $client->create_lead(
			array(
				'email_address' => 'a@example.com',
				'phone_number'  => '+442079460018',
			)
		);
		$this->assertGreaterThanOrEqual(920000, $created['lead_id']);
	}

	public function test_demo_mode_passes_paging_through_so_pages_do_not_overlap(): void
	{
		$client = $this->client(Settings::DEMO_TOKEN, 'anything');
		$range  = array(
			'start_date' => '2025-11-13',
			'end_date'   => '2026-12-17',
		);

		$first  = $client->get_leads($range + array('page_number' => 1));
		$second = $client->get_leads($range + array('page_number' => 2));

		$this->assertSame(1, $first['page_number']);
		$this->assertSame(2, $second['page_number']);
		$this->assertGreaterThanOrEqual(2, $first['total_pages']);
		$this->assertSame($first['total_pages'], $second['total_pages']);
		$this->assertSame($first['total_leads'], $second['total_leads']);
		$this->assertSame(array(), array_intersect(array_column($first['leads'], 'lead_id'), array_column($second['leads'], 'lead_id')));
	}

	/**
	 * @dataProvider demo_scenario_provider
	 *
	 * @param string $scenario  Suffix of the demo token.
	 * @param string $code      Expected error code.
	 * @param bool   $retryable Whether a retry could help.
	 */
	public function test_demo_failure_keys_behave_like_the_real_failures(string $scenario, string $code, bool $retryable): void
	{
		$this->http_never_called();
		$client = $this->client(Settings::DEMO_TOKEN . '_' . $scenario, 'anything');

		$this->assert_failure($client->test_connection(), $code, $retryable);
		$this->assert_failure($client->create_lead(array('email_address' => 'a@example.com')), $code, $retryable);
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function demo_scenario_provider(): array
	{
		return array(
			'401'     => array('401', Client::ERROR_AUTH_FAILED, false),
			'429'     => array('429', Client::ERROR_RATE_LIMITED, true),
			'500'     => array('500', Client::ERROR_SERVER, true),
			'400'     => array('400', Client::ERROR_REJECTED, false),
			'timeout' => array('timeout', Client::ERROR_TIMEOUT, true),
		);
	}

	public function test_demo_401_shows_the_wording_of_the_live_api(): void
	{
		$error = $this->client(Settings::DEMO_TOKEN . '_401', 'anything')->test_connection();

		$this->assertStringContainsString('Authentication not provided.', $error->get_error_message());
	}

	public function test_an_unknown_demo_key_says_which_ones_exist(): void
	{
		$error = $this->assert_failure($this->client(Settings::DEMO_TOKEN . '_nope', 'anything')->test_connection(), Client::ERROR_REJECTED, false);

		$this->assertStringContainsString('Unknown demo scenario', $error->get_error_message());
		$this->assertStringContainsString('401', $error->get_error_message());
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * A client with the given credentials saved. An empty token saves nothing.
	 *
	 * @param string $token  API token.
	 * @param string $secret API secret.
	 */
	private function client(string $token = self::TOKEN, string $secret = self::SECRET): Client
	{
		$settings = new Settings();

		if ('' !== $token) {
			$this->assertTrue($settings->update(array('api_token' => $token, 'api_secret' => $secret)));
		}

		return new Client($settings, new DemoResponder('', $this->now));
	}

	/**
	 * Makes wp_remote_request() return $result once, and records what it was sent.
	 *
	 * @param array<string, mixed>|\WP_Error $result What WordPress would return.
	 */
	private function http_responds_with($result): void
	{
		Functions\expect('wp_remote_request')
			->once()
			->andReturnUsing(
				function (string $url, array $args) use ($result) {
					$this->requests[] = array(
						'url'  => $url,
						'args' => $args,
					);

					return $result;
				}
			);
	}

	/**
	 * Fails the test if anything tries to make an HTTP request.
	 */
	private function http_never_called(): void
	{
		Functions\expect('wp_remote_request')->never();
	}

	/**
	 * A response shaped like wp_remote_request() returns.
	 *
	 * @param int                        $status HTTP status.
	 * @param array<string,mixed>|string $body   Body; arrays are JSON encoded.
	 * @return array<string, mixed>
	 */
	private function response(int $status, $body): array
	{
		return array(
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'body'     => is_string($body) ? $body : (string) wp_json_encode($body),
			'headers'  => array(),
		);
	}

	/**
	 * Asserts a WP_Error with a given code and retryable flag, and returns it.
	 *
	 * @param mixed  $result    Value returned by the client.
	 * @param string $code      Expected error code.
	 * @param bool   $retryable Expected retryable flag.
	 */
	private function assert_failure($result, string $code, bool $retryable): \WP_Error
	{
		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame($code, $result->get_error_code());
		$this->assertSame($retryable, Client::is_retryable($result));

		return $result;
	}
}
