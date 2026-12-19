<?php
/**
 * Puts the plugin together and starts it.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS;

use WHATCLEADS\Admin\ActivationRedirect;
use WHATCLEADS\Admin\DeactivationPrompt;
use WHATCLEADS\Admin\Page;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Frontend\Assets;
use WHATCLEADS\Frontend\FormBlock;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Frontend\Shortcode;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Rest\LeadsController;
use WHATCLEADS\Rest\SettingsController;
use WHATCLEADS\Rest\SubmissionController;
use WHATCLEADS\Submissions\Handler;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Submissions\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that knows which parts the plugin has and how they fit
 * together. Everything else receives what it needs from here, so each part can
 * be tested on its own.
 *
 * The main plugin file does one thing: calls register() when WordPress has
 * loaded all plugins.
 *
 * Deactivating and uninstalling are not set up here. Deactivation is hooked in
 * the main plugin file (it removes the cron events with Queue::unschedule_all),
 * and uninstall.php removes everything the plugin stored.
 *
 * Disconnecting: SettingsController announces whatcleads_disconnected, and each
 * part that keeps data listens for it and removes its own (the leads cache,
 * the retry queue, the demo leads, the demo failure count). Nothing here needs
 * to know what they are.
 */
final class Plugin {

	/**
	 * Plugin folder path, with a trailing slash.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Plugin folder URL, with a trailing slash.
	 *
	 * @var string
	 */
	private string $url;

	/**
	 * The plugin version, used to refresh browser caches.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * The plugin's basename (folder/file.php), which WordPress uses to name it.
	 * Null means work it out from the main file.
	 *
	 * @var string|null
	 */
	private ?string $basename;

	/**
	 * Creates the plugin.
	 *
	 * @param string      $dir      Plugin folder path. Defaults to WHATCLEADS_DIR.
	 * @param string      $url      Plugin folder URL. Defaults to WHATCLEADS_URL.
	 * @param string      $version  Plugin version. Defaults to WHATCLEADS_VERSION.
	 * @param string|null $basename Plugin basename. Defaults to the main file's.
	 */
	public function __construct( string $dir = WHATCLEADS_DIR, string $url = WHATCLEADS_URL, string $version = WHATCLEADS_VERSION, ?string $basename = null ) {
		$this->dir      = $dir;
		$this->url      = $url;
		$this->version  = $version;
		$this->basename = $basename;
	}

	/**
	 * Builds the parts and hooks them into WordPress.
	 */
	public function register(): void {
		$settings = new Settings();
		$settings->register();

		// One client, shared: it is what talks to WhatConverts (or, in demo mode, to the demo).
		$client = new Client( $settings );

		$leads = new LeadsService( $client, $settings );
		$leads->register();

		$queue = new Queue( $client, new Store(), $settings );
		$queue->register();

		// Demo mode's own data. Each removes itself when the admin disconnects.
		( new DemoLeads() )->register();
		( new DemoFailures() )->register();

		( new SettingsController( $settings, $client ) )->register();
		( new LeadsController( $leads ) )->register();
		( new SubmissionController( new Handler( $client, $queue, new RateLimiter() ) ) )->register();

		$assets_url = $this->url . 'assets/';
		( new Assets( $assets_url, $this->version ) )->register();

		// The shortcode and the block share one renderer, so two forms on the same page get different ids.
		$renderer = new FormRenderer( $settings, $assets_url );
		( new Shortcode( $renderer ) )->register();
		( new FormBlock( $renderer, $this->dir . 'build/form-block' ) )->register();

		// Menus, admin scripts and the question on the Plugins screen are for the admin only.
		if ( is_admin() ) {
			( new Page( $this->dir, $this->url ) )->register();
			( new ActivationRedirect( $settings ) )->register();
			( new DeactivationPrompt( $this->basename ?? plugin_basename( WHATCLEADS_FILE ), $assets_url, $this->version ) )->register();
		}
	}
}
