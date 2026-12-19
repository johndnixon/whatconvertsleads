<?php
/**
 * Tests for opening the Settings screen after the plugin is activated.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Admin\ActivationRedirect;
use WHATCLEADS\Admin\Page;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Admin\ActivationRedirect
 */
final class ActivationRedirectTest extends TestCase {

	private const SETTINGS_URL = 'https://example.test/wp-admin/options-general.php?page=whatconvertsleads-settings';

	/**
	 * Transients: name => array( value, lifetime ).
	 *
	 * @var array<string, array{0: mixed, 1: int}>
	 */
	private array $transients = array();

	private bool $ajax          = false;
	private bool $network_admin = false;
	private bool $can_manage    = true;

	/**
	 * Redirects made, in order.
	 *
	 * @var array<int, string>
	 */
	private array $redirects = array();

	private array $get_backup = array();

	protected function setUp(): void {
		parent::setUp();

		$this->get_backup    = $_GET;
		$_GET                = array();
		$this->transients    = array();
		$this->ajax          = false;
		$this->network_admin = false;
		$this->can_manage    = true;
		$this->redirects     = array();

		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value, int $lifetime = 0 ): bool {
				$this->transients[ $name ] = array( $value, $lifetime );

				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $name ) => $this->transients[ $name ][0] ?? false );
		Functions\when( 'delete_transient' )->alias(
			function ( string $name ): bool {
				unset( $this->transients[ $name ] );

				return true;
			}
		);
		Functions\when( 'wp_doing_ajax' )->alias( fn(): bool => $this->ajax );
		Functions\when( 'is_network_admin' )->alias( fn(): bool => $this->network_admin );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => 'manage_options' === $cap && $this->can_manage );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . ltrim( $path, '/' ) );
	}

	protected function tearDown(): void {
		$_GET = $this->get_backup;

		parent::tearDown();
	}

	private function connect(): void {
		$this->assertTrue( ( new Settings() )->update( array( 'api_token' => 'token123', 'api_secret' => 'secret456' ) ) );
	}

	private function redirect(): ActivationRedirect {
		return new ActivationRedirect( new Settings() );
	}

	private function activate(): void {
		ActivationRedirect::flag();
	}

	// ---- the activation hook -------------------------------------------------------------

	public function test_activating_leaves_a_note_that_expires_by_itself(): void {
		$this->activate();

		$this->assertSame( array( '1', 60 ), $this->transients[ ActivationRedirect::FLAG_TRANSIENT ] );
	}

	public function test_activating_for_the_whole_network_leaves_no_note(): void {
		ActivationRedirect::flag( true );

		$this->assertSame( array(), $this->transients );
	}

	public function test_the_note_is_named_like_everything_else_the_plugin_stores(): void {
		$this->assertStringStartsWith( 'whatcleads_', ActivationRedirect::FLAG_TRANSIENT );
	}

	// ---- hooks ---------------------------------------------------------------------------

	public function test_register_hooks_admin_init(): void {
		$redirect = $this->redirect();

		Actions\expectAdded( 'admin_init' )->once()->with( array( $redirect, 'maybe_redirect' ) );

		$redirect->register();
	}

	// ---- when it sends the person to Settings ---------------------------------------------

	public function test_the_next_admin_page_after_activation_goes_to_settings(): void {
		$this->activate();

		$this->assertSame( self::SETTINGS_URL, $this->redirect()->redirect_url() );
	}

	public function test_the_address_is_the_settings_page_the_menu_adds(): void {
		$this->activate();

		$this->assertSame( 'https://example.test/wp-admin/' . Page::settings_menu_slug(), $this->redirect()->redirect_url() );
	}

	public function test_it_happens_once(): void {
		$this->activate();

		$this->assertNotNull( $this->redirect()->redirect_url() );
		$this->assertNull( $this->redirect()->redirect_url(), 'The note was used up.' );
		$this->assertSame( array(), $this->transients );
	}

	public function test_nothing_happens_when_the_plugin_was_not_just_activated(): void {
		$this->assertNull( $this->redirect()->redirect_url() );
	}

	public function test_the_redirect_is_a_safe_one_and_stops_the_request(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/ActivationRedirect.php' );

		$this->assertMatchesRegularExpression( '/wp_safe_redirect\(\s*\$url\s*\)\s*;\s*exit\s*;/', $source );
		$this->assertStringNotContainsString( 'wp_redirect(', $source );
	}

	public function test_maybe_redirect_does_not_redirect_when_there_is_nothing_to_do(): void {
		Functions\expect( 'wp_safe_redirect' )->never();

		$this->redirect()->maybe_redirect();
	}

	// ---- when it does not ----------------------------------------------------------------------

	public function test_a_site_that_is_already_connected_stays_where_it_is(): void {
		$this->connect();
		$this->activate();

		$this->assertNull( $this->redirect()->redirect_url(), 'Switching on again after a temporary deactivation.' );
		$this->assertSame( array(), $this->transients, 'The note is used up either way.' );
	}

	public function test_a_site_in_demo_mode_counts_as_connected(): void {
		$this->assertTrue( ( new Settings() )->update( array( 'api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything' ) ) );
		$this->activate();

		$this->assertNull( $this->redirect()->redirect_url() );
	}

	public function test_a_site_that_was_disconnected_is_sent_to_settings_again(): void {
		$this->connect();
		$this->options = array(); // What Disconnect leaves.
		$this->activate();

		$this->assertSame( self::SETTINGS_URL, $this->redirect()->redirect_url() );
	}

	public function test_activating_several_plugins_at_once_does_not_redirect(): void {
		$_GET['activate-multi'] = 'true';
		$this->activate();

		$this->assertNull( $this->redirect()->redirect_url() );
		$this->assertSame( array(), $this->transients, 'The note is used up, so the next page does not redirect either.' );
	}

	public function test_a_background_request_does_not_use_up_the_note(): void {
		$this->activate();
		$this->ajax = true;

		$this->assertNull( $this->redirect()->redirect_url() );

		$this->ajax = false;
		$this->assertSame( self::SETTINGS_URL, $this->redirect()->redirect_url(), 'The next real page still redirects.' );
	}

	public function test_the_network_admin_does_not_redirect_or_use_up_the_note(): void {
		$this->activate();
		$this->network_admin = true;

		$this->assertNull( $this->redirect()->redirect_url() );
		$this->assertArrayHasKey( ActivationRedirect::FLAG_TRANSIENT, $this->transients );
	}

	public function test_someone_who_may_not_manage_options_is_not_sent_to_a_page_they_cannot_open(): void {
		$this->activate();
		$this->can_manage = false;

		$this->assertNull( $this->redirect()->redirect_url() );
		$this->assertSame( array(), $this->transients );
	}
}