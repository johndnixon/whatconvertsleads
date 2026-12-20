<?php
/**
 * Checks README.md, the file for reviewers, against the plugin it describes.
 *
 * It answers questions about security, failure and AI use. The numbers in the
 * answers are read from the code here so they cannot drift.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit;

use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Fields;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Submissions\Store;

/**
 * @coversNothing
 */
final class ReviewerReadmeTest extends PhpUnitTestCase {

	private string $root = '';

	private string $text = '';

	/**
	 * README.md as written, with its line breaks.
	 */
	private string $raw = '';

	protected function setUp(): void {
		parent::setUp();

		$this->root = dirname( __DIR__, 2 );
		$this->assertFileExists( $this->root . '/README.md' );

		$contents = (string) file_get_contents( $this->root . '/README.md' );
		$this->assertNotSame( '', trim( $contents ), 'README.md exists but is empty. Copy the delivered README.md over it.' );

		// One line of plain words: line breaks and spacing differences do not matter.
		$this->raw  = $contents;
		$this->text = (string) preg_replace( '/\s+/', ' ', $contents );
	}

	public function test_it_answers_the_three_questions_under_their_own_headings(): void {
		foreach ( array( '## Install, run and test', '## Filters and actions', '## How the form is sent to WhatConverts', '### Assumptions', '## Security', '## Failure', '## AI' ) as $heading ) {
			$this->assertStringContainsString( $heading, $this->text, $heading );
		}
	}

	public function test_it_ships_with_the_plugin_and_the_decisions_file_stays_in_the_repository(): void {
		$ignore = (string) file_get_contents( $this->root . '/.distignore' );

		$this->assertDoesNotMatchRegularExpression( '#^/?README\.md$#mi', $ignore, 'README.md is part of the plugin.' );
		$this->assertMatchesRegularExpression( '#^/DECISIONS\.md$#m', $ignore );
	}

	// ---- the hooks and the assumptions are the same as in the code and in readme.txt -----------------

	/**
	 * The text under a "## " heading of README.md, up to the next one.
	 *
	 * @param string $title Heading text without the "## ".
	 */
	private function part( string $title ): string {
		$this->assertSame( 1, preg_match( '/^## ' . preg_quote( $title, '/' ) . '[^\n]*\n(.*?)(?=^## |\z)/ms', $this->raw, $m ), $title );

		return $m[1];
	}

	/**
	 * The text under a "== " heading of readme.txt.
	 *
	 * @param string $title Heading text.
	 */
	private function readme_txt_part( string $title ): string {
		$readme = (string) file_get_contents( $this->root . '/readme.txt' );
		$this->assertSame( 1, preg_match( '/^== ' . preg_quote( $title, '/' ) . ' ==\n(.*?)(?=^== |\z)/ms', $readme, $m ), $title );

		return $m[1];
	}

	/**
	 * @return array{filters: array<int, string>, actions: array<int, string>}
	 */
	private function hooks_in_the_code(): array {
		$found    = array( 'filters' => array(), 'actions' => array() );
		$includes = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root . '/includes' ) );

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
	 * Hook names listed under "### Filters" and "### Actions".
	 *
	 * @return array{filters: array<int, string>, actions: array<int, string>}
	 */
	private function hooks_listed(): array {
		$part  = $this->part( 'Filters and actions' );
		$found = array( 'filters' => array(), 'actions' => array() );

		foreach ( array( 'filters' => 'Filters', 'actions' => 'Actions' ) as $kind => $title ) {
			$this->assertSame( 1, preg_match( '/^### ' . $title . '\n(.*?)(?=^### |\z)/ms', $part, $block ), $title );
			preg_match_all( '/^\* `(whatcleads_[a-z_]+)`/m', $block[1], $names );
			$found[ $kind ] = $names[1];
		}

		return $found;
	}

	public function test_every_filter_and_action_the_plugin_runs_is_listed(): void {
		$code   = $this->hooks_in_the_code();
		$listed = $this->hooks_listed();

		$this->assertNotEmpty( $code['filters'] );
		$this->assertNotEmpty( $code['actions'] );
		$this->assertEqualsCanonicalizing( $code['filters'], $listed['filters'], 'Filters in the code and in README.md differ.' );
		$this->assertEqualsCanonicalizing( $code['actions'], $listed['actions'], 'Actions in the code and in README.md differ.' );
	}

	public function test_the_two_hooks_the_brief_asks_for_are_listed_with_their_arguments(): void {
		$this->assertStringContainsString( '`whatcleads_lead_payload` (array `$fields`)', $this->raw );
		$this->assertStringContainsString( '`whatcleads_lead_created` (int `$lead_id`, array `$fields`, bool `$is_demo_mode`)', $this->raw );
	}

	public function test_the_hook_list_and_the_assumptions_are_the_same_text_as_in_readme_txt(): void {
		$pairs = array(
			array( 'Filters and actions', 'Developer hooks' ),
			array( 'How the form is sent to WhatConverts', 'How the form is sent to WhatConverts' ),
		);

		foreach ( $pairs as list( $here, $there ) ) {
			preg_match_all( '/^\* .+$/m', $this->readme_txt_part( $there ), $items );
			$this->assertNotEmpty( $items[0], $there );

			$mine = (string) preg_replace( '/\s+/', ' ', $this->part( $here ) );

			foreach ( $items[0] as $item ) {
				$this->assertStringContainsString( (string) preg_replace( '/\s+/', ' ', $item ), $mine, 'README.md and readme.txt differ in: ' . substr( $item, 0, 70 ) );
			}
		}
	}

	public function test_the_example_code_is_valid_php_and_uses_real_hooks(): void {
		$this->assertSame( 1, preg_match( '/```php\n(.*?)\n```/s', $this->raw, $m ), 'The examples are there.' );

		// Throws a ParseError when the code is not valid PHP.
		$tokens = token_get_all( "<?php\n" . $m[1], TOKEN_PARSE );
		$this->assertNotEmpty( $tokens );

		$code = $this->hooks_in_the_code();
		preg_match_all( '/add_(?:filter|action)\(\s*\'(whatcleads_[a-z_]+)\'/', $m[1], $used );
		$this->assertNotEmpty( $used[1] );

		foreach ( $used[1] as $hook ) {
			$this->assertContains( $hook, array_merge( $code['filters'], $code['actions'] ), $hook );
		}

		$this->assertMatchesRegularExpression( '/10,\s*3\s*\n?\s*\);/', $m[1], 'The action example asks for all three values.' );
	}

	public function test_the_security_answer_matches_the_code(): void {
		$this->assertSame( 'manage_options', Settings::CAPABILITY );
		$this->assertStringContainsString( '`manage_options`', $this->text );

		$client = (string) file_get_contents( $this->root . '/includes/Api/Client.php' );
		$this->assertMatchesRegularExpression( "/'redirection'\\s*=>\\s*0\\b/", $client );
		$this->assertStringContainsString( 'redirects are never followed', $this->text );

		$this->assertSame( 600, RateLimiter::DEFAULT_WINDOW );
		$this->assertStringContainsString( '5 submissions per 10 minutes', $this->text );
		$this->assertStringContainsString( 'honeypot', $this->text );
	}

	public function test_the_failure_answer_matches_the_code(): void {
		$client = (string) file_get_contents( $this->root . '/includes/Api/Client.php' );
		$this->assertMatchesRegularExpression( '/private const TIMEOUT\s*=\s*15;/', $client );
		$this->assertStringContainsString( '15 second timeout', $this->text );
		$this->assertStringContainsString( 'up to 15 seconds', $this->text );

		$this->assertSame( array( 300, 1800, 7200, 43200, 86400 ), Queue::DEFAULT_DELAYS );
		$this->assertStringContainsString( 'after 5 minutes, 30 minutes, 2 hours, 12 hours and 24 hours', $this->text );

		$this->assertSame( 30, Store::RETENTION_DAYS );
		$this->assertStringContainsString( 'deleted after 30 days', $this->text );

		$this->assertSame( 30, Queue::RESUME_DELAY );
		$this->assertStringContainsString( 'one-off sweep 30 seconds after reactivation', $this->text );
	}

	public function test_the_failure_answer_says_rejected_credentials_keep_the_submission(): void {
		$this->assertStringContainsString( 'rejects the API credentials, which only the admin can fix, the submission is saved', $this->text );
		$this->assertStringContainsString( 'the first one comes 30 seconds later', $this->text );
		$this->assertStringNotContainsString( '(for example bad credentials, or a value WhatConverts rejects) is not retried', $this->text );
	}

	public function test_the_ai_answer_names_the_bug_the_fix_and_how_it_was_found(): void {
		foreach ( array( 'deactivated and reactivated', 'every scheduled task', 'found by hand', 'none ran that sequence' ) as $phrase ) {
			$this->assertStringContainsString( $phrase, $this->text, $phrase );
		}
	}

	public function test_the_install_and_test_commands_it_gives_exist(): void {
		$this->assertStringContainsString( '## Install, run and test', $this->text );

		$composer = json_decode( (string) file_get_contents( $this->root . '/composer.json' ), true );
		$package  = json_decode( (string) file_get_contents( $this->root . '/package.json' ), true );

		$this->assertArrayHasKey( 'test', $composer['scripts'], 'composer test' );
		$this->assertStringContainsString( 'composer test', $this->text );

		foreach ( array( 'build', 'test:js', 'lint:js' ) as $script ) {
			$this->assertArrayHasKey( $script, $package['scripts'], 'npm run ' . $script );
			$this->assertStringContainsString( 'npm run ' . $script, $this->text, $script );
		}

		foreach ( array( 'bin/build.sh', 'bin/vendor-intl-tel-input.sh' ) as $script ) {
			$this->assertFileExists( $this->root . '/' . $script );
			$this->assertStringContainsString( $script, $this->text, $script );
		}

		$this->assertStringContainsString( 'whatcleads_demo', $this->text );
	}

	public function test_the_coding_standards_file_is_valid_and_matches_the_plugin(): void {
		$path = $this->root . '/phpcs.xml.dist';
		$this->assertFileExists( $path );

		$xml = simplexml_load_file( $path );
		$this->assertNotFalse( $xml, 'phpcs.xml.dist is valid XML.' );

		$text = (string) file_get_contents( $path );
		$this->assertStringContainsString( 'value="whatconvertsleads"', $text, 'text domain' );
		$this->assertStringContainsString( 'value="WHATCLEADS"', $text, 'prefix' );
		$this->assertStringContainsString( 'name="minimum_wp_version" value="6.4"', $text );
		$this->assertStringContainsString( 'name="testVersion" value="8.0-"', $text );
		$this->assertMatchesRegularExpression( '#^/phpcs\.xml\.dist$#m', (string) file_get_contents( $this->root . '/.distignore' ) );
	}

	public function test_it_points_to_the_other_documents_that_exist(): void {
		foreach ( array( 'readme.txt', 'DECISIONS.md' ) as $file ) {
			$this->assertStringContainsString( '`' . $file . '`', $this->text, $file );
			$this->assertFileExists( $this->root . '/' . $file );
		}
	}

	// ---- the shortcode and its options ----------------------------------------------------------------

	public function test_both_readmes_document_the_shortcode_and_its_options_as_the_code_has_them(): void {
		$readme_txt = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $this->root . '/readme.txt' ) );

		foreach ( array( 'README.md' => $this->text, 'readme.txt' => $readme_txt ) as $file => $text ) {
			foreach ( array( '[whatconverts_form]', '[whatconverts_form form_name="Contact page" button_text="Get in touch"]', '`form_name`', '`button_text`', 'WhatConverts Form', 'Website form', '100 characters', '40 characters' ) as $needle ) {
				$this->assertStringContainsString( $needle, $text, $file . ' should mention ' . $needle );
			}
		}

		// The numbers and defaults written there are the ones in the code.
		$this->assertSame( 100, Fields::MAX_FORM_NAME );
		$this->assertSame( 'Website form', Fields::DEFAULT_FORM_NAME );
		$this->assertSame( 40, ( new \ReflectionClassConstant( FormRenderer::class, 'MAX_BUTTON_TEXT' ) )->getValue() );

		$renderer = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $this->root . '/includes/Frontend/FormRenderer.php' ) );
		$this->assertStringContainsString( "__( 'Send', 'whatconvertsleads' )", $renderer, 'The default button label is "Send".' );

		// The shortcode has exactly these two attributes, and its tag is the one documented.
		$source = (string) file_get_contents( $this->root . '/includes/Frontend/Shortcode.php' );
		$this->assertSame( 1, preg_match( '/shortcode_atts\(\s*array\((.*?)\)\s*,/s', $source, $found ), 'Could not find the shortcode attributes.' );
		preg_match_all( "/'([a-z_]+)'\\s*=>/", $found[1], $keys );
		$this->assertSame( array( 'form_name', 'button_text' ), $keys[1] );
		$this->assertStringContainsString( "'whatconverts_form'", $source );
	}

	public function test_the_using_the_form_section_comes_before_the_hooks(): void {
		$this->assertMatchesRegularExpression( '/## Using the form.*## Filters and actions/s', $this->raw );
	}
}