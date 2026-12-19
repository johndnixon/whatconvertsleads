<?php
/**
 * Tests for credential storage, validation and masking.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Settings;

final class SettingsTest extends TestCase {

	private const TOKEN  = 'tok123';
	private const SECRET = 'supersecret12345';

	private Settings $settings;

	protected function setUp(): void {
		parent::setUp();

		$this->settings = new Settings();
	}

	// ---------------------------------------------------------------------
	// Registration
	// ---------------------------------------------------------------------

	public function test_the_setting_is_registered_on_init(): void {
		Actions\expectAdded( 'init' )->once()->with( array( $this->settings, 'register_setting' ) );

		$this->settings->register();
	}

	public function test_the_setting_is_not_exposed_through_the_rest_api(): void {
		Functions\expect( 'register_setting' )
			->once()
			->with(
				Settings::GROUP,
				Settings::OPTION,
				\Mockery::on(
					static fn( array $args ): bool => false === $args['show_in_rest']
						&& array( 'WHATCLEADS\Settings', 'sanitize_option' ) === array( get_class( $args['sanitize_callback'][0] ), $args['sanitize_callback'][1] )
				)
			);

		$this->settings->register_setting();
	}

	// ---------------------------------------------------------------------
	// Saving
	// ---------------------------------------------------------------------

	public function test_valid_credentials_are_saved_without_autoload(): void {
		$this->assertTrue( $this->save() );

		$this->assertSame( self::TOKEN, $this->settings->get_token() );
		$this->assertSame( self::SECRET, $this->settings->get_secret() );
		$this->assertTrue( $this->settings->has_credentials() );
		$this->assertFalse( $this->autoload[ Settings::OPTION ], 'Credentials should not load on every request.' );
	}

	public function test_nothing_is_saved_until_both_credentials_exist(): void {
		$this->assertFalse( $this->settings->has_credentials() );
		$this->assertSame( '', $this->settings->get_token() );
		$this->assertSame( '', $this->settings->get_secret() );
	}

	public function test_saving_the_same_values_again_counts_as_success(): void {
		$this->save();

		$this->assertTrue( $this->save() );
	}

	public function test_surrounding_whitespace_is_trimmed(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => "  tok123\n", 'api_secret' => ' ' . self::SECRET . ' ' ) ) );

		$this->assertSame( self::TOKEN, $this->settings->get_token() );
		$this->assertSame( self::SECRET, $this->settings->get_secret() );
	}

	public function test_a_blank_secret_keeps_the_saved_one_when_the_token_is_unchanged(): void {
		$this->save();

		$this->assertTrue( $this->settings->update( array( 'api_token' => self::TOKEN, 'api_secret' => '' ) ) );
		$this->assertSame( self::SECRET, $this->settings->get_secret() );
	}

	public function test_a_new_token_must_come_with_its_secret(): void {
		$this->save();

		$result = $this->settings->update( array( 'api_token' => 'newtoken', 'api_secret' => '' ) );

		$this->assert_has_error( $result, 'whatcleads_secret_required', 'api_secret' );
		$this->assertSame( self::TOKEN, $this->settings->get_token(), 'The old credentials must survive a rejected save.' );
		$this->assertSame( self::SECRET, $this->settings->get_secret() );
	}

	// ---------------------------------------------------------------------
	// Validation
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider invalid_input_provider
	 *
	 * @param mixed  $input Input passed to update().
	 * @param string $code  Expected error code.
	 * @param string $field Field the error belongs to.
	 */
	public function test_invalid_input_is_rejected_with_an_error_naming_the_field( $input, string $code, string $field ): void {
		$this->assert_has_error( $this->settings->update( $input ), $code, $field );
		$this->assertArrayNotHasKey( Settings::OPTION, $this->options, 'Nothing should be saved.' );
	}

	/**
	 * @return array<string, array{mixed, string, string}>
	 */
	public static function invalid_input_provider(): array {
		return array(
			'missing token'             => array( array( 'api_token' => '', 'api_secret' => 'x' ), 'whatcleads_token_required', 'api_token' ),
			'token with a space'        => array( array( 'api_token' => 'to ken', 'api_secret' => 'x' ), 'whatcleads_token_invalid', 'api_token' ),
			'token with a colon'        => array( array( 'api_token' => 'a:b', 'api_secret' => 'x' ), 'whatcleads_token_invalid', 'api_token' ),
			'token too long'            => array( array( 'api_token' => str_repeat( 'a', 256 ), 'api_secret' => 'x' ), 'whatcleads_token_invalid', 'api_token' ),
			'token not plain text'      => array( array( 'api_token' => 'tökén', 'api_secret' => 'x' ), 'whatcleads_token_invalid', 'api_token' ),
			'missing secret'            => array( array( 'api_token' => 't', 'api_secret' => '' ), 'whatcleads_secret_required', 'api_secret' ),
			'secret with a space'       => array( array( 'api_token' => 't', 'api_secret' => 'sec ret' ), 'whatcleads_secret_invalid', 'api_secret' ),
			'secret too long'           => array( array( 'api_token' => 't', 'api_secret' => str_repeat( 'a', 256 ) ), 'whatcleads_secret_invalid', 'api_secret' ),
			'masked value sent back'    => array( array( 'api_token' => 't', 'api_secret' => '••••••••2345' ), 'whatcleads_secret_invalid', 'api_secret' ),
			'input is not an array'     => array( 'nope', 'whatcleads_token_required', 'api_token' ),
			'values are arrays'         => array( array( 'api_token' => array( 'x' ), 'api_secret' => array( 'y' ) ), 'whatcleads_token_required', 'api_token' ),
			'null input'                => array( null, 'whatcleads_token_required', 'api_token' ),
		);
	}

	public function test_a_colon_is_fine_in_the_secret_but_not_the_token(): void {
		$this->assertTrue( $this->settings->update( array( 'api_token' => self::TOKEN, 'api_secret' => 'ab:cd12345678' ) ) );
	}

	public function test_both_fields_are_reported_when_both_are_missing(): void {
		$result = $this->settings->update( array() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array( 'whatcleads_token_required', 'whatcleads_secret_required' ), $result->get_error_codes() );
	}

	public function test_saving_through_the_settings_api_keeps_the_old_value_and_reports_errors(): void {
		$this->save();
		Functions\expect( 'add_settings_error' )->twice();

		$kept = $this->settings->sanitize_option( array( 'api_token' => '', 'api_secret' => '' ) );

		$this->assertSame( $this->options[ Settings::OPTION ], $kept );
	}

	public function test_saving_through_the_settings_api_accepts_valid_input(): void {
		Functions\expect( 'add_settings_error' )->never();

		$this->assertSame(
			array( 'api_token' => self::TOKEN, 'api_secret' => self::SECRET ),
			$this->settings->sanitize_option( array( 'api_token' => self::TOKEN, 'api_secret' => self::SECRET ) )
		);
	}

	// ---------------------------------------------------------------------
	// Masking: the secret is never given back in full
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider masking_provider
	 *
	 * @param string $secret   Saved secret.
	 * @param string $expected What an admin may see.
	 */
	public function test_the_secret_is_masked( string $secret, string $expected ): void {
		$this->settings->update( array( 'api_token' => self::TOKEN, 'api_secret' => $secret ) );

		$this->assertSame( $expected, $this->settings->get_masked_secret() );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function masking_provider(): array {
		return array(
			'long secret shows the last four'   => array( 'supersecret12345', '••••••••2345' ),
			'exactly twelve shows the last four' => array( '123456789012', '••••••••9012' ),
			'short secret is fully hidden'      => array( 'short1', '••••••••' ),
		);
	}

	public function test_there_is_no_mask_when_nothing_is_saved(): void {
		$this->assertSame( '', $this->settings->get_masked_secret() );
	}

	public function test_the_public_view_never_contains_the_secret(): void {
		$this->save();

		$view = $this->settings->get_public_view();

		$this->assertSame( self::TOKEN, $view['api_token'] );
		$this->assertTrue( $view['has_secret'] );
		$this->assertNotContains( self::SECRET, $view );
		$this->assertStringNotContainsString( self::SECRET, (string) json_encode( $view ) );
	}

	// ---------------------------------------------------------------------
	// Demo mode and disconnecting
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider demo_token_provider
	 *
	 * @param string $token    Saved token.
	 * @param bool   $is_demo  Whether demo mode should be on.
	 * @param string $scenario Expected scenario name.
	 */
	public function test_demo_mode_is_chosen_by_the_token( string $token, bool $is_demo, string $scenario ): void {
		$this->settings->update( array( 'api_token' => $token, 'api_secret' => 'anything' ) );

		$this->assertSame( $is_demo, $this->settings->is_demo_mode() );
		$this->assertSame( $scenario, $this->settings->get_demo_scenario() );
		$this->assertSame( $is_demo, $this->settings->get_public_view()['is_demo_mode'] );
	}

	/**
	 * @return array<string, array{string, bool, string}>
	 */
	public static function demo_token_provider(): array {
		return array(
			'demo key'                => array( 'whatcleads_demo', true, '' ),
			'failure key'             => array( 'whatcleads_demo_401', true, '401' ),
			'timeout key'             => array( 'whatcleads_demo_timeout', true, 'timeout' ),
			'bare underscore'         => array( 'whatcleads_demo_', true, '' ),
			'similar but not a key'   => array( 'whatcleads_demox', false, '' ),
			'prefix only'             => array( 'whatcleads_dem', false, '' ),
			'real-looking token'      => array( 'tok123', false, '' ),
		);
	}

	public function test_a_real_token_turns_demo_mode_off_again(): void {
		$this->settings->update( array( 'api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'x' ) );
		$this->assertTrue( $this->settings->is_demo_mode() );

		$this->save();

		$this->assertFalse( $this->settings->is_demo_mode() );
	}

	public function test_disconnecting_removes_the_credentials(): void {
		$this->save();

		$this->settings->clear();

		$this->assertFalse( $this->settings->has_credentials() );
		$this->assertArrayNotHasKey( Settings::OPTION, $this->options );
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * Saves the standard valid credentials.
	 *
	 * @return true|\WP_Error
	 */
	private function save() {
		return $this->settings->update( array( 'api_token' => self::TOKEN, 'api_secret' => self::SECRET ) );
	}

	/**
	 * Asserts a result is a WP_Error that includes a code, and that the error
	 * names the field it belongs to.
	 *
	 * @param mixed  $result Value returned by update().
	 * @param string $code   Expected error code.
	 * @param string $field  Expected field.
	 */
	private function assert_has_error( $result, string $code, string $field ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertContains( $code, $result->get_error_codes() );
		$this->assertSame( array( 'field' => $field ), $result->get_error_data( $code ) );
	}
}
