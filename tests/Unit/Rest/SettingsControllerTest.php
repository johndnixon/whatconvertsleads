<?php

/**
 * Tests for the settings REST controller.
 *
 * Uses the real Settings and Client classes with a faked options table. Where a
 * test needs the API to answer, it uses demo mode or the mocked HTTP layer, so
 * no test makes a real request.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Rest;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Rest\SettingsController;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class SettingsControllerTest extends TestCase
{

    private const TOKEN  = 'tok123';
    private const SECRET = 's3cr3t-value-1234';

    private Settings $settings;

    private SettingsController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings   = new Settings();
        $this->controller = new SettingsController(
            $this->settings,
            new Client($this->settings, new DemoResponder('', gmmktime(12, 0, 0, 12, 17, 2026)))
        );
    }

    // ---------------------------------------------------------------------
    // Registration
    // ---------------------------------------------------------------------

    public function test_register_hooks_the_routes_into_rest_api_init(): void
    {
        Actions\expectAdded('rest_api_init')->once()->with(array($this->controller, 'register_routes'));

        $this->controller->register();
    }

    public function test_the_routes_and_their_methods(): void
    {
        $routes = $this->registered_routes();

        $this->assertSame(array('/settings', '/connection-test'), array_keys($routes));
        $this->assertSame(
            array('GET', 'POST', 'DELETE'),
            array_column($routes['/settings'], 'methods')
        );
        $this->assertSame(array('POST'), array_column($routes['/connection-test'], 'methods'));
    }

    public function test_every_route_is_in_the_plugins_namespace_and_checks_permission(): void
    {
        $namespaces = array();

        Functions\expect('register_rest_route')
            ->twice()
            ->andReturnUsing(
                function (string $namespace, string $route, array $args) use (&$namespaces): bool {
                    $namespaces[] = $namespace;
                    $endpoints    = isset($args['methods']) ? array($args) : $args;

                    foreach ($endpoints as $endpoint) {
                        $this->assertSame(
                            array($this->controller, 'check_permission'),
                            $endpoint['permission_callback'],
                            "$route {$endpoint['methods']} must check permission."
                        );
                        $this->assertIsCallable($endpoint['callback']);
                    }

                    return true;
                }
            );

        $this->controller->register_routes();

        $this->assertSame(array('whatconvertsleads/v1', 'whatconvertsleads/v1'), $namespaces);
    }

    public function test_the_connection_test_route_takes_no_input(): void
    {
        $method = new \ReflectionMethod($this->controller, 'test_connection');

        $this->assertSame(0, $method->getNumberOfParameters(), 'It must only use the saved credentials.');

        $args = $this->registered_routes()['/connection-test'][0];
        $this->assertArrayNotHasKey('args', $args);
    }

    public function test_saving_accepts_only_the_token_and_secret_as_strings(): void
    {
        $args = $this->registered_routes()['/settings'][1]['args'];

        $this->assertSame(array('api_token', 'api_secret'), array_keys($args));
        $this->assertSame('string', $args['api_token']['type']);
        $this->assertSame('string', $args['api_secret']['type']);
        $this->assertFalse($args['api_secret']['required'], 'A blank secret means keep the saved one.');
    }

    // ---------------------------------------------------------------------
    // Permission
    // ---------------------------------------------------------------------

    public function test_administrators_are_allowed(): void
    {
        Functions\expect('current_user_can')->once()->with('manage_options')->andReturn(true);

        $this->assertTrue($this->controller->check_permission());
    }

    public function test_everyone_else_is_refused_with_the_status_wordpress_would_use(): void
    {
        Functions\expect('current_user_can')->once()->with('manage_options')->andReturn(false);
        Functions\when('rest_authorization_required_code')->justReturn(403);

        $result = $this->controller->check_permission();

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('rest_forbidden', $result->get_error_code());
        $this->assertSame(array('status' => 403), $result->get_error_data());
    }

    public function test_a_logged_out_visitor_gets_a_401(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('rest_authorization_required_code')->justReturn(401);

        $this->assertSame(array('status' => 401), $this->controller->check_permission()->get_error_data());
    }

    // ---------------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------------

    public function test_nothing_saved_gives_an_empty_view(): void
    {
        $this->assertSame(
            array(
                'api_token'     => '',
                'has_secret'    => false,
                'masked_secret' => '',
                'is_demo_mode'  => false,
                'demo_scenario' => '',
            ),
            $this->controller->get_settings()
        );
    }

    public function test_the_view_masks_the_secret_and_never_contains_it(): void
    {
        $this->save(self::TOKEN, self::SECRET);

        $view = $this->controller->get_settings();

        $this->assertSame(self::TOKEN, $view['api_token']);
        $this->assertTrue($view['has_secret']);
        $this->assertSame('••••••••1234', $view['masked_secret']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($view));
        $this->assertStringNotContainsString('s3cr3t', (string) json_encode($view));
        $this->assertArrayNotHasKey('api_secret', $view);
    }

    // ---------------------------------------------------------------------
    // Saving
    // ---------------------------------------------------------------------

    public function test_saving_stores_the_credentials_and_returns_the_new_view(): void
    {
        $view = $this->controller->save_settings($this->request(self::TOKEN, self::SECRET));

        $this->assertSame(self::TOKEN, $view['api_token']);
        $this->assertTrue($view['has_secret']);
        $this->assertSame(self::TOKEN, $this->settings->get_token());
        $this->assertSame(self::SECRET, $this->settings->get_secret());
        $this->assertFalse($this->autoload[Settings::OPTION], 'Credentials must not be autoloaded.');
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($view));
    }

    public function test_a_blank_secret_keeps_the_saved_one_when_the_token_is_unchanged(): void
    {
        $this->save(self::TOKEN, self::SECRET);

        $result = $this->controller->save_settings($this->request(self::TOKEN, ''));

        $this->assertIsArray($result);
        $this->assertSame(self::SECRET, $this->settings->get_secret());
    }

    public function test_a_secret_that_is_not_sent_at_all_is_treated_as_blank(): void
    {
        $this->save(self::TOKEN, self::SECRET);
        $request = new \WP_REST_Request('POST', '/whatconvertsleads/v1/settings');
        $request->set_param('api_token', self::TOKEN);

        $this->assertIsArray($this->controller->save_settings($request));
        $this->assertSame(self::SECRET, $this->settings->get_secret());
    }

    public function test_a_new_secret_replaces_the_saved_one(): void
    {
        $this->save(self::TOKEN, self::SECRET);

        $this->controller->save_settings($this->request(self::TOKEN, 'another-secret-9876'));

        $this->assertSame('another-secret-9876', $this->settings->get_secret());
    }

    public function test_a_new_token_without_a_secret_is_refused_and_nothing_changes(): void
    {
        $this->save(self::TOKEN, self::SECRET);

        $result = $this->controller->save_settings($this->request('different-token', ''));

        $this->assert_rest_error($result, 'whatcleads_secret_required', 400, 'api_secret');
        $this->assertSame(self::TOKEN, $this->settings->get_token());
        $this->assertSame(self::SECRET, $this->settings->get_secret());
    }

    /**
     * @dataProvider invalid_credentials_provider
     *
     * @param string|null $token  Token sent.
     * @param string|null $secret Secret sent.
     * @param string      $code   Expected error code.
     * @param string      $field  Expected field.
     */
    public function test_invalid_credentials_get_a_400_naming_the_field(?string $token, ?string $secret, string $code, string $field): void
    {
        $result = $this->controller->save_settings($this->request($token, $secret));

        $this->assert_rest_error($result, $code, 400, $field);
        $this->assertSame(array(), $this->options, 'Nothing may be saved.');
    }

    /**
     * @return array<string, array{string|null, string|null, string, string}>
     */
    public static function invalid_credentials_provider(): array
    {
        return array(
            'nothing sent'            => array(null, null, 'whatcleads_token_required', 'api_token'),
            'blank token'             => array('', self::SECRET, 'whatcleads_token_required', 'api_token'),
            'token with a space'      => array('bad token', self::SECRET, 'whatcleads_token_invalid', 'api_token'),
            'token with a colon'      => array('a:b', self::SECRET, 'whatcleads_token_invalid', 'api_token'),
            'no secret for a new key' => array(self::TOKEN, null, 'whatcleads_secret_required', 'api_secret'),
            'secret with a space'     => array(self::TOKEN, 'has a space', 'whatcleads_secret_invalid', 'api_secret'),
        );
    }

    public function test_a_failed_database_write_is_a_500_not_a_400(): void
    {
        Functions\when('update_option')->justReturn(false);

        $result = $this->controller->save_settings($this->request(self::TOKEN, self::SECRET));

        $this->assert_rest_error($result, 'whatcleads_save_failed', 500, '');
    }

    public function test_an_error_never_repeats_the_secret_back(): void
    {
        $result = $this->controller->save_settings($this->request('bad token', self::SECRET));

        $this->assertStringNotContainsString(self::SECRET, (string) json_encode(array($result->errors, $result->error_data)));
    }

    // ---------------------------------------------------------------------
    // Disconnecting
    // ---------------------------------------------------------------------

    public function test_disconnecting_removes_the_credentials_and_returns_an_empty_view(): void
    {
        $this->save(self::TOKEN, self::SECRET);
        Actions\expectDone('whatcleads_disconnected')->once();

        $view = $this->controller->delete_settings();

        $this->assertSame(array(), $this->options);
        $this->assertSame('', $view['api_token']);
        $this->assertFalse($view['has_secret']);
        $this->assertFalse($this->settings->has_credentials());
    }

    public function test_disconnecting_tells_the_rest_of_the_plugin_to_remove_its_data_after_the_credentials_are_gone(): void
    {
        $this->save(self::TOKEN, self::SECRET);
        $credentials_gone_when_notified = null;

        Actions\expectDone('whatcleads_disconnected')
            ->once()
            ->whenHappen(
                function () use (&$credentials_gone_when_notified): void {
                    $credentials_gone_when_notified = ! $this->settings->has_credentials();
                }
            );

        $this->controller->delete_settings();

        $this->assertTrue($credentials_gone_when_notified);
    }

    public function test_disconnecting_when_nothing_is_saved_still_runs_cleanup(): void
    {
        Actions\expectDone('whatcleads_disconnected')->once();

        $this->assertFalse($this->controller->delete_settings()['has_secret']);
    }

    // ---------------------------------------------------------------------
    // Connection test
    // ---------------------------------------------------------------------

    public function test_the_connection_test_reports_success_in_demo_mode(): void
    {
        $this->save(Settings::DEMO_TOKEN, self::SECRET);
        Functions\expect('wp_remote_request')->never();

        $this->assertSame(
            array(
                'success'      => true,
                'code'         => '',
                'message'      => 'Connected.',
                'is_demo_mode' => true,
            ),
            $this->controller->test_connection()
        );
    }

    /**
     * @dataProvider failure_scenario_provider
     *
     * @param string $scenario Demo scenario.
     * @param string $code     Error code the client reports.
     */
    public function test_failures_are_a_normal_answer_with_the_reason(string $scenario, string $code): void
    {
        $this->save(Settings::DEMO_TOKEN . '_' . $scenario, self::SECRET);

        $answer = $this->controller->test_connection();

        $this->assertFalse($answer['success']);
        $this->assertSame($code, $answer['code']);
        $this->assertNotSame('', $answer['message']);
        $this->assertTrue($answer['is_demo_mode']);
        $this->assertSame(array('success', 'code', 'message', 'is_demo_mode'), array_keys($answer));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failure_scenario_provider(): array
    {
        return array(
            'wrong credentials' => array('401', Client::ERROR_AUTH_FAILED),
            'rate limited'      => array('429', Client::ERROR_RATE_LIMITED),
            'server error'      => array('500', Client::ERROR_SERVER),
            'rejected request'  => array('400', Client::ERROR_REJECTED),
            'timeout'           => array('timeout', Client::ERROR_TIMEOUT),
        );
    }

    public function test_the_connection_test_without_credentials_does_not_send_anything(): void
    {
        Functions\expect('wp_remote_request')->never();

        $answer = $this->controller->test_connection();

        $this->assertFalse($answer['success']);
        $this->assertSame(Client::ERROR_NOT_CONFIGURED, $answer['code']);
        $this->assertFalse($answer['is_demo_mode']);
    }

    public function test_a_real_rejection_says_to_check_the_credentials_and_is_not_marked_demo(): void
    {
        $this->save(self::TOKEN, self::SECRET);
        Functions\expect('wp_remote_request')
            ->once()
            ->andReturn(
                array(
                    'response' => array(
                        'code'    => 401,
                        'message' => 'Unauthorized',
                    ),
                    'body'     => '{"error_message": "Authentication not provided."}',
                )
            );

        $answer = $this->controller->test_connection();

        $this->assertFalse($answer['success']);
        $this->assertSame(Client::ERROR_AUTH_FAILED, $answer['code']);
        $this->assertStringContainsString('Check your API token and secret', $answer['message']);
        $this->assertFalse($answer['is_demo_mode']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($answer));
    }

    public function test_a_real_success_is_reported_as_connected(): void
    {
        $this->save(self::TOKEN, self::SECRET);
        Functions\expect('wp_remote_request')
            ->once()
            ->andReturn(
                array(
                    'response' => array(
                        'code'    => 200,
                        'message' => 'OK',
                    ),
                    'body'     => '{"page_number":1,"leads_per_page":1,"total_pages":0,"total_leads":0,"leads":[]}',
                )
            );

        $this->assertTrue($this->controller->test_connection()['success']);
    }

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

    /**
     * Saves credentials directly, as an earlier visit to the screen would have.
     *
     * @param string $token  Token.
     * @param string $secret Secret.
     */
    private function save(string $token, string $secret): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => $token, 'api_secret' => $secret)));
    }

    /**
     * A POST /settings request. A null value means the field was not sent.
     *
     * @param string|null $token  Token.
     * @param string|null $secret Secret.
     */
    private function request(?string $token, ?string $secret): \WP_REST_Request
    {
        $request = new \WP_REST_Request('POST', '/whatconvertsleads/v1/settings');

        if (null !== $token) {
            $request->set_param('api_token', $token);
        }

        if (null !== $secret) {
            $request->set_param('api_secret', $secret);
        }

        return $request;
    }

    /**
     * Registers the routes and returns them as route => list of endpoints.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function registered_routes(): array
    {
        $routes = array();

        Functions\expect('register_rest_route')
            ->twice()
            ->andReturnUsing(
                function (string $namespace, string $route, array $args) use (&$routes): bool {
                    $routes[$route] = isset($args['methods']) ? array($args) : $args;

                    return true;
                }
            );

        $this->controller->register_routes();

        return $routes;
    }

    /**
     * Asserts a REST error with a status and the field it belongs to.
     *
     * @param mixed  $result Value returned by the controller.
     * @param string $code   Expected error code.
     * @param int    $status Expected HTTP status.
     * @param string $field  Expected field, or empty.
     */
    private function assert_rest_error($result, string $code, int $status, string $field): void
    {
        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame($code, $result->get_error_code());
        $this->assertSame(
            array(
                'status' => $status,
                'field'  => $field,
            ),
            $result->get_error_data()
        );
        $this->assertNotSame('', $result->get_error_message());
    }
}
