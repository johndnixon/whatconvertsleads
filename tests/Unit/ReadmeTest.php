<?php
/**
 * Checks readme.txt against the plugin it describes.
 *
 * The readme makes promises (versions, what is sent to WhatConverts, how long
 * data is kept, which shortcode and filters exist). These tests read the real
 * plugin and fail when the readme and the plugin disagree.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit;

use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\Store;

/**
 * @coversNothing
 */
final class ReadmeTest extends PhpUnitTestCase {

	private string $readme = '';

	private string $main_file = '';

	protected function setUp(): void {
		parent::setUp();

		$root = dirname( __DIR__, 2 );
		$this->assertFileExists( $root . '/readme.txt' );

		$this->readme    = (string) file_get_contents( $root . '/readme.txt' );
		$this->main_file = (string) file_get_contents( $root . '/whatconvertsleads.php' );
	}

	/**
	 * A line of the plugin file's header, such as "Version".
	 */
	private function plugin_header( string $name ): string {
		$this->assertSame( 1, preg_match( '/^\s*\*\s*' . preg_quote( $name, '/' ) . ':\s*(.+?)\s*$/m', $this->main_file, $m ), "Header $name not found." );

		return $m[1];
	}

	/**
	 * A "Name: value" line from the top of the readme.
	 */
	private function readme_header( string $name ): string {
		$top = (string) strstr( $this->readme, "\n\n", true );
		$this->assertSame( 1, preg_match( '/^' . preg_quote( $name, '/' ) . ':\s*(.+?)\s*$/m', $top, $m ), "Readme header $name not found." );

		return $m[1];
	}

	/**
	 * The text of a "== Section ==" of the readme.
	 */
	private function section( string $title ): string {
		$this->assertSame( 1, preg_match( '/^== ' . preg_quote( $title, '/' ) . ' ==\s*$(.*?)(?=^== |\z)/ms', $this->readme, $m ), "Section $title not found." );

		return $m[1];
	}

	// ---- the header agrees with the plugin ------------------------------------------------

	public function test_the_name_matches_the_plugin(): void {
		$this->assertStringStartsWith( '=== ' . $this->plugin_header( 'Plugin Name' ) . ' ===', $this->readme );
	}

	public function test_the_stable_tag_is_the_plugin_version(): void {
		$this->assertSame( $this->plugin_header( 'Version' ), $this->readme_header( 'Stable tag' ) );
		$this->assertMatchesRegularExpression( "/define\\(\\s*'WHATCLEADS_VERSION',\\s*'" . preg_quote( $this->readme_header( 'Stable tag' ), '/' ) . "'\\s*\\)/", $this->main_file );
	}

	public function test_the_requirements_match_the_plugin(): void {
		$this->assertSame( $this->plugin_header( 'Requires at least' ), $this->readme_header( 'Requires at least' ) );
		$this->assertSame( $this->plugin_header( 'Requires PHP' ), $this->readme_header( 'Requires PHP' ) );
		$this->assertSame( '>=8.0', preg_replace( '/^(\d)/', '>=$1', $this->readme_header( 'Requires PHP' ) ), 'composer.json asks for the same PHP.' );
	}

	public function test_the_license_matches_the_plugin(): void {
		$this->assertSame( 'GPL-2.0-or-later', $this->plugin_header( 'License' ) );
		$this->assertSame( 'GPLv2 or later', $this->readme_header( 'License' ) );
		$this->assertSame( $this->plugin_header( 'License URI' ), $this->readme_header( 'License URI' ) );
	}

	public function test_tested_up_to_looks_like_a_wordpress_version(): void {
		$this->assertMatchesRegularExpression( '/^\d+\.\d+(\.\d+)?$/', $this->readme_header( 'Tested up to' ) );
	}

	public function test_the_short_description_and_tags_fit_wordpress_org_limits(): void {
		$top   = (string) strstr( $this->readme, "\n== ", true );
		$parts = preg_split( '/\n\n/', trim( $top ) );
		$short = trim( (string) end( $parts ) );

		$this->assertNotSame( '', $short );
		$this->assertLessThanOrEqual( 150, mb_strlen( $short ), 'The short description may be at most 150 characters.' );
		$this->assertLessThanOrEqual( 5, count( explode( ',', $this->readme_header( 'Tags' ) ) ), 'At most five tags are used.' );
	}

	public function test_the_required_sections_are_there(): void {
		foreach ( array( 'Description', 'External services', 'Privacy', 'Installation', 'Frequently Asked Questions', 'How the form is sent to WhatConverts', 'Developer hooks', 'Third-party code', 'Source code', 'Changelog' ) as $title ) {
			$this->assertNotSame( '', trim( $this->section( $title ) ), $title );
		}
	}

	// ---- the external service is disclosed ------------------------------------------------------

	public function test_the_external_service_is_named_with_its_address_terms_and_privacy_policy(): void {
		$section = $this->section( 'External services' );

		$this->assertStringContainsString( 'https://app.whatconverts.com/api/v1/', $section );
		$this->assertStringContainsString( 'https://www.whatconverts.com/terms-of-use', $section );
		$this->assertStringContainsString( 'https://www.whatconverts.com/privacy-policy', $section );
	}

	public function test_the_api_address_in_the_readme_is_the_one_the_plugin_uses(): void {
		$this->assertSame( 1, preg_match( "/define\(\s*'WHATCLEADS_API_BASE_URL',\s*'([^']+)'/", $this->main_file, $m ) );
		$this->assertStringContainsString( $m[1], $this->section( 'External services' ) );
	}

	public function test_it_says_what_is_sent_and_what_is_not(): void {
		$section = $this->section( 'External services' );

		foreach ( array( 'name', 'email address', 'phone number', 'message', 'form name', 'without any query string', 'IP address is not sent' ) as $phrase ) {
			$this->assertStringContainsString( $phrase, $section, $phrase );
		}
	}

	// ---- numbers the readme states are the numbers in the code -----------------------------------------

	public function test_the_retention_period_matches_the_code(): void {
		$this->assertStringContainsString( 'deleted after ' . Store::RETENTION_DAYS . ' days', $this->section( 'Privacy' ) );
	}

	public function test_the_retry_times_match_the_code(): void {
		$this->assertSame( array( 300, 1800, 7200, 43200, 86400 ), Queue::DEFAULT_DELAYS );
		$this->assertStringContainsString( 'after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours', $this->section( 'Privacy' ) );
	}

	public function test_the_rate_limit_matches_the_code(): void {
		$this->assertSame( 600, \WHATCLEADS\Submissions\RateLimiter::DEFAULT_WINDOW );
		$this->assertStringContainsString( '5 in 10 minutes', $this->section( 'Privacy' ) );
	}

	public function test_the_cache_time_matches_the_code(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Leads/LeadsService.php' );
		$this->assertMatchesRegularExpression( "/'whatcleads_leads_cache_ttl',\\s*600\\s*\\)/", $source );
		$this->assertStringContainsString( '10 minutes', $this->section( 'Description' ) );
		$this->assertStringContainsString( '10 minutes', $this->section( 'Privacy' ) );
		$this->assertStringContainsString( '`whatcleads_leads_cache_ttl` (int `$seconds`): how long the Leads screen keeps results. The default is 600.', $this->section( 'Developer hooks' ) );
	}

	// ---- the mapping to the API is written down -------------------------------------------------------

	public function test_every_field_sent_to_whatconverts_is_in_the_mapping(): void {
		$section = $this->section( 'How the form is sent to WhatConverts' );
		$fields  = \WHATCLEADS\Submissions\Fields::to_lead_fields(
			array(
				'name'       => 'Ann',
				'email'      => 'ann@example.com',
				'phone'      => '+1 202 555 0143',
				'phone_e164' => '+12025550143',
				'message'    => 'Hello',
				'form_name'  => 'Contact',
				'page_url'   => 'https://example.com/contact',
			)
		);

		foreach ( array_keys( $fields ) as $key ) {
			$this->assertStringContainsString( '`' . $key . '`', $section, $key );
		}

		foreach ( array_keys( $fields['additional_fields'] ) as $label ) {
			$this->assertStringContainsString( '`additional_fields[' . $label . ']`', $section, $label );
		}

		$this->assertStringContainsString( '`additional_fields[' . \WHATCLEADS\Submissions\Fields::LABEL_PHONE_AS_TYPED . ']`', $section );
	}

	public function test_the_mapping_names_what_is_left_out_on_purpose(): void {
		$section = $this->section( 'How the form is sent to WhatConverts' );

		foreach ( array( 'profile_id', 'ip_address', 'landing_url' ) as $name ) {
			$this->assertStringContainsString( '`' . $name . '`', $section, $name );
		}

		$fields = \WHATCLEADS\Submissions\Fields::to_lead_fields( array( 'name' => 'Ann', 'email' => 'a@example.com' ) );
		$this->assertArrayNotHasKey( 'ip_address', $fields );
		$this->assertArrayNotHasKey( 'profile_id', $fields );
		$this->assertArrayNotHasKey( 'landing_url', $fields );
	}

	public function test_the_assumptions_match_the_numbers_in_the_code(): void {
		$section = $this->section( 'How the form is sent to WhatConverts' );

		$this->assertSame( 400, \WHATCLEADS\Leads\LeadsService::MAX_RANGE_DAYS );
		$this->assertSame( 25, \WHATCLEADS\Leads\LeadsService::DEFAULT_PER_PAGE );
		$this->assertSame( 100, \WHATCLEADS\Leads\LeadsService::MAX_PER_PAGE );
		$this->assertSame( 5, count( Queue::DEFAULT_DELAYS ) );

		$this->assertStringContainsString( '400 days', $section );
		$this->assertStringContainsString( '25 leads a page by default and at most 100', $section );
		$this->assertStringContainsString( 'up to five more times, after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours', $section );
		$this->assertStringContainsString( '`error_message`', $section );
		$this->assertStringContainsString( '10 minutes', $section );
	}

	public function test_the_handling_of_rejected_credentials_is_documented_as_the_code_does_it(): void {
		$this->assertTrue( Queue::can_wait( new \WP_Error( \WHATCLEADS\Api\Client::ERROR_AUTH_FAILED, 'x', array( 'retryable' => false ) ) ) );

		$faq = $this->section( 'Frequently Asked Questions' );
		$this->assertStringContainsString( 'If WhatConverts refuses the API token and secret, the submission is kept too', $faq );
		$this->assertStringContainsString( 'within a minute or so', $faq );
		$this->assertStringContainsString( '401 means the credentials were refused', $this->section( 'How the form is sent to WhatConverts' ) );
		$this->assertStringNotContainsString( '401 means the credentials were refused and is not retried', $this->readme );
		$this->assertSame( 30, Queue::RESUME_DELAY );
		$this->assertStringContainsString( 'starting 30 seconds later', $this->section( 'How the form is sent to WhatConverts' ) );
	}

	// ---- the features it names exist -----------------------------------------------------------------------

	public function test_the_shortcode_and_the_block_are_named_as_the_plugin_names_them(): void {
		$description = $this->section( 'Description' );

		$this->assertStringContainsString( '[' . \WHATCLEADS\Frontend\Shortcode::TAG . ']', $description );
		$this->assertStringContainsString( 'form_name="Contact page" button_text="Get in touch"', $description );

		$block = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/form-block/block.json' ), true );
		$this->assertIsArray( $block );
		$this->assertStringContainsString( '"' . $block['title'] . '"', $description );
		$this->assertStringContainsString( '(' . ucfirst( $block['category'] ) . ' category)', $description );
	}

	public function test_the_demo_token_is_the_real_one(): void {
		$this->assertStringContainsString( '`' . Settings::DEMO_TOKEN . '`', $this->section( 'Description' ) );
	}

	/**
	 * Hook names the plugin runs: filters and actions, read from includes/.
	 *
	 * @return array{filters: array<int, string>, actions: array<int, string>}
	 */
	private function hooks_in_the_code(): array {
		$found    = array( 'filters' => array(), 'actions' => array() );
		$includes = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );

		foreach ( $includes as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}

			$source = (string) file_get_contents( $file->getPathname() );

			foreach ( array( 'filters' => 'apply_filters', 'actions' => 'do_action' ) as $kind => $function ) {
				if ( preg_match_all( '/\b' . $function . '\(\s*\'(whatcleads_[a-z_]+)\'/', $source, $m ) ) {
					$found[ $kind ] = array_merge( $found[ $kind ], $m[1] );
				}
			}
		}

		return array(
			'filters' => array_values( array_unique( $found['filters'] ) ),
			'actions' => array_values( array_unique( $found['actions'] ) ),
		);
	}

	/**
	 * Hook names the readme documents, in backticks at the start of a list item,
	 * under "Filters" or "Actions".
	 *
	 * @return array{filters: array<int, string>, actions: array<int, string>}
	 */
	private function hooks_in_the_readme(): array {
		$section = $this->section( 'Developer hooks' );
		$parts   = preg_split( '/^\*\*(Filters|Actions|Examples)\*\*\s*$/m', $section, -1, PREG_SPLIT_DELIM_CAPTURE );
		$found   = array( 'filters' => array(), 'actions' => array() );

		for ( $i = 1; $i < count( (array) $parts ); $i += 2 ) {
			$kind = strtolower( $parts[ $i ] );

			if ( isset( $found[ $kind ] ) ) {
				preg_match_all( '/^\* `(whatcleads_[a-z_]+)`/m', $parts[ $i + 1 ], $m );
				$found[ $kind ] = $m[1];
			}
		}

		return $found;
	}

	public function test_every_filter_and_action_the_plugin_runs_is_documented(): void {
		$code   = $this->hooks_in_the_code();
		$readme = $this->hooks_in_the_readme();

		$this->assertNotEmpty( $code['filters'], 'The search for filters still finds them.' );
		$this->assertNotEmpty( $code['actions'], 'The search for actions still finds them.' );

		$this->assertEqualsCanonicalizing( $code['filters'], $readme['filters'], 'Filters in the code and in the readme differ.' );
		$this->assertEqualsCanonicalizing( $code['actions'], $readme['actions'], 'Actions in the code and in the readme differ.' );
	}

	public function test_the_two_hooks_the_scope_asks_for_exist_and_are_documented(): void {
		$readme = $this->hooks_in_the_readme();

		$this->assertContains( 'whatcleads_lead_payload', $readme['filters'], 'A filter that changes the lead payload.' );
		$this->assertContains( 'whatcleads_lead_created', $readme['actions'], 'An action that reacts to a sent lead.' );
	}

	public function test_the_documented_arguments_are_the_ones_the_hooks_pass(): void {
		$client = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Api/Client.php' );
		$hooks  = $this->section( 'Developer hooks' );

		$this->assertMatchesRegularExpression( '/do_action\(\s*\'whatcleads_lead_created\',\s*\$lead_id,\s*\$fields,\s*\$this->settings->is_demo_mode\(\)\s*\)/', $client );
		$this->assertStringContainsString( '`whatcleads_lead_created` (int `$lead_id`, array `$fields`, bool `$is_demo_mode`)', $hooks );
		$this->assertMatchesRegularExpression( '/apply_filters\(\s*\'whatcleads_lead_payload\',\s*\$fields\s*\)/', $client );
		$this->assertStringContainsString( '`whatcleads_lead_payload` (array `$fields`)', $hooks );
	}

	public function test_the_example_code_in_the_readme_is_valid_php_and_uses_real_hooks(): void {
		$section = $this->section( 'Developer hooks' );

		$this->assertSame( 1, preg_match( '/^\*\*Examples\*\*\s*$(.*)\z/ms', $section, $m ), 'The examples are there.' );

		// Indented code blocks: lines that start with four spaces.
		$code = implode( "\n", array_map( static fn( string $line ): string => substr( $line, 4 ), array_filter( explode( "\n", $m[1] ), static fn( string $line ): bool => str_starts_with( $line, '    ' ) ) ) );
		$this->assertNotSame( '', trim( $code ) );

		try {
			token_get_all( "<?php\n" . $code, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			$this->fail( 'The example code does not parse: ' . $e->getMessage() );
		}

		$real = $this->hooks_in_the_code();
		preg_match_all( "/add_(?:filter|action)\\(\\s*'(whatcleads_[a-z_]+)'/", $code, $used );
		$this->assertNotEmpty( $used[1] );

		foreach ( $used[1] as $name ) {
			$this->assertContains( $name, array_merge( $real['filters'], $real['actions'] ), "The example uses $name, which the plugin does not run." );
		}

		$this->assertMatchesRegularExpression( '/whatcleads_lead_created.*?10,\s*3\s*\)/s', $code, 'The action example asks for all three arguments.' );
	}

	public function test_the_third_party_library_is_credited_with_its_real_version(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/bin/vendor-intl-tel-input.sh' );
		$this->assertSame( 1, preg_match( '/^VERSION="([^"]+)"/m', $script, $m ) );

		$third_party = $this->section( 'Third-party code' );
		$this->assertStringContainsString( 'intl-tel-input** ' . $m[1], $third_party );
		$this->assertStringContainsString( 'MIT', $third_party );
		$this->assertStringContainsString( 'Apache License 2.0', $third_party );
	}

	public function test_no_file_the_readme_calls_ours_is_missing(): void {
		$root = dirname( __DIR__, 2 );

		foreach ( array( 'src', 'assets/form.js', 'assets/deactivate.js', 'bin/vendor-intl-tel-input.sh' ) as $path ) {
			$this->assertFileExists( "$root/$path", $path );
		}
	}
}