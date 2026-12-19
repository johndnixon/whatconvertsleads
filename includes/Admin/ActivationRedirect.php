<?php
/**
 * Opens the Settings screen the first time the plugin is switched on.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Admin;

use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sending a new admin straight to the Settings screen saves them hunting for
 * where to enter the API token and secret.
 *
 * Two steps, because WordPress does not allow a redirect inside the activation
 * hook itself (it runs before the page that follows is built):
 *
 * 1. flag(), called by the activation hook, leaves a short-lived note.
 * 2. On the next admin request, maybe_redirect() finds the note, removes it and
 *    sends the person to Settings.
 *
 * The person is NOT sent there when:
 *
 * - the API token and secret are already saved (switching the plugin back on
 *   after a temporary deactivation keeps them, so there is nothing to set up),
 * - several plugins were activated together (the bulk action), where a redirect
 *   would cut the others' notices short,
 * - the activation was for the whole network, or the page being loaded is the
 *   network admin or a background request,
 * - the person may not open the Settings screen.
 *
 * The note expires after a minute, so a plugin activated from the command line
 * does not send the next admin to Settings hours later.
 */
final class ActivationRedirect {

	/**
	 * Name of the note. It is a transient, so it also goes away by itself.
	 */
	public const FLAG_TRANSIENT = 'whatcleads_activated';

	/**
	 * How long the note lasts, in seconds.
	 */
	public const FLAG_LIFETIME = 60;

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Creates the activation redirect.
	 *
	 * @param Settings $settings Tells whether the API token and secret are saved.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Activation hook. Static, so it can run before the plugin has started.
	 *
	 * @param bool $network_wide True when activated for the whole network.
	 */
	public static function flag( $network_wide = false ): void {
		if ( $network_wide ) {
			return;
		}

		set_transient( self::FLAG_TRANSIENT, '1', self::FLAG_LIFETIME );
	}

	/**
	 * Hooks into WordPress. Call this only in the admin.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * Sends the person to Settings if the plugin has just been activated.
	 */
	public function maybe_redirect(): void {
		$url = $this->redirect_url();

		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * The address to send the person to, or null to stay where they are. Removes
	 * the note when the request is one it was meant for.
	 */
	public function redirect_url(): ?string {
		// admin-ajax.php and the like also run admin_init. They must not use up the note.
		if ( wp_doing_ajax() || is_network_admin() || false === get_transient( self::FLAG_TRANSIENT ) ) {
			return null;
		}

		delete_transient( self::FLAG_TRANSIENT );

		// Set by WordPress itself after "Activate" in the bulk actions. Only read, never acted on.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['activate-multi'] ) ) {
			return null;
		}

		if ( ! current_user_can( Settings::CAPABILITY ) || $this->settings->has_credentials() ) {
			return null;
		}

		return admin_url( Page::settings_menu_slug() );
	}
}
