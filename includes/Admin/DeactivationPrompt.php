<?php
/**
 * The "temporarily or permanently?" question on the Plugins screen.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * When someone clicks Deactivate for this plugin, a small box asks whether they
 * want to switch it off for now or remove it for good.
 *
 * - Temporarily is the ordinary Deactivate link. Nothing is deleted: settings,
 *   the saved API token and secret, and submissions waiting to be sent all stay,
 *   so switching the plugin back on picks up where it left off.
 * - Permanently goes to this class's own address (admin-post.php), which
 *   deactivates the plugin and then deletes it the way WordPress's own Delete
 *   link does. WordPress runs uninstall.php as part of deleting, and that is
 *   what removes everything the plugin stored. Cleanup happens at uninstall and
 *   nowhere else.
 *
 * The question is asked by assets/deactivate.js on plugins.php, and only for
 * people who may both deactivate and delete plugins. If the script fails, the
 * normal Deactivate link still works. Deactivating from the bulk actions
 * skips the question and keeps the data.
 *
 * If the files cannot be deleted from here (some hosts ask for FTP details),
 * the person is sent to WordPress's own "Delete Plugin" screen, which handles
 * that. By then the plugin is already deactivated.
 */
final class DeactivationPrompt {

	/**
	 * The admin-post action and the nonce for it.
	 */
	public const ACTION = 'whatcleads_remove';

	public const SCRIPT_HANDLE = 'whatcleads-deactivate';

	public const STYLE_HANDLE = 'whatcleads-deactivate';

	/**
	 * The plugins screen's hook suffix.
	 */
	private const SCREEN = 'plugins.php';

	/**
	 * The plugin's basename, e.g. whatconvertsleads/whatconvertsleads.php.
	 *
	 * @var string
	 */
	private string $basename;

	/**
	 * Folder holding the front-end files, as a URL with a trailing slash.
	 *
	 * @var string
	 */
	private string $assets_url;

	/**
	 * Plugin version, used to refresh browser caches.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Creates the deactivation prompt.
	 *
	 * @param string $basename   Plugin basename (folder/file.php).
	 * @param string $assets_url Folder URL of the front-end files.
	 * @param string $version    Plugin version.
	 */
	public function __construct( string $basename, string $assets_url, string $version ) {
		$this->basename   = $basename;
		$this->assets_url = trailingslashit( $assets_url );
		$this->version    = $version;
	}

	/**
	 * Hooks into WordPress. Call this only in the admin.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_remove' ) );
	}

	/**
	 * Loads the prompt, on the Plugins screen only.
	 *
	 * @param mixed $hook_suffix The screen WordPress is loading.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( self::SCREEN !== $hook_suffix || is_network_admin() || ! $this->may_remove() ) {
			return;
		}

		wp_enqueue_style( self::STYLE_HANDLE, $this->assets_url . 'deactivate.css', array(), $this->version );
		wp_enqueue_script( self::SCRIPT_HANDLE, $this->assets_url . 'deactivate.js', array(), $this->version, true );

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.whatcleadsDeactivate = ' . wp_json_encode( $this->config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);
	}

	/**
	 * Deactivates and deletes the plugin, then goes back to the Plugins screen.
	 * Reached from the "Remove permanently" link.
	 */
	public function handle_remove(): void {
		wp_safe_redirect( $this->remove() );
		exit;
	}

	/**
	 * Does the removal and says where to go next.
	 *
	 * @return string Address to send the browser to.
	 */
	public function remove(): string {
		check_admin_referer( self::ACTION );

		if ( ! $this->may_remove() ) {
			wp_die(
				esc_html__( 'Sorry, you are not allowed to remove this plugin.', 'whatconvertsleads' ),
				'',
				array( 'response' => 403 )
			);
		}

		if ( is_plugin_active( $this->basename ) ) {
			deactivate_plugins( $this->basename );
		}

		// This also runs uninstall.php, which removes the plugin's data.
		$result = delete_plugins( array( $this->basename ) );

		if ( true === $result ) {
			// The Plugins screen reads this to say the plugin was deleted.
			set_transient( 'plugins_delete_result_' . get_current_user_id(), $result );

			return self_admin_url( 'plugins.php?deleted=1' );
		}

		// Needs more than this request can do (for example FTP details). Hand over
		// to WordPress's own Delete screen, which asks for them.
		return add_query_arg(
			array(
				'action'   => 'delete-selected',
				'checked'  => array( $this->basename ),
				'_wpnonce' => wp_create_nonce( 'bulk-plugins' ),
			),
			self_admin_url( 'plugins.php' )
		);
	}

	/**
	 * Whether the current person may deactivate and delete this plugin. Both are
	 * needed: the prompt offers both ways out.
	 */
	private function may_remove(): bool {
		return current_user_can( 'deactivate_plugin', $this->basename ) && current_user_can( 'delete_plugins' );
	}

	/**
	 * What assets/deactivate.js needs.
	 *
	 * @return array<string, mixed>
	 */
	private function config(): array {
		return array(
			'basename'  => $this->basename,
			'removeUrl' => add_query_arg(
				array(
					'action'   => self::ACTION,
					'_wpnonce' => wp_create_nonce( self::ACTION ),
				),
				admin_url( 'admin-post.php' )
			),
			'strings'   => array(
				'title'       => __( 'Deactivate WhatConverts Lead Connector?', 'whatconvertsleads' ),
				'keepLabel'   => __( 'Deactivate temporarily', 'whatconvertsleads' ),
				'keepText'    => __( 'Turns the plugin off but keeps your settings, your API token and secret, and any form submissions still waiting to be sent. Switch it back on whenever you like.', 'whatconvertsleads' ),
				'removeLabel' => __( 'Remove permanently', 'whatconvertsleads' ),
				'removeText'  => __( 'Turns the plugin off and deletes it, along with everything it stored on this site: your API token and secret, saved settings, and any form submissions not yet sent. Leads already in WhatConverts are not affected.', 'whatconvertsleads' ),
				'cancelLabel' => __( 'Cancel', 'whatconvertsleads' ),
			),
		);
	}
}
