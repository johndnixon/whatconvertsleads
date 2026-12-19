<?php
/**
 * Base class for unit tests.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;

/**
 * Sets up Brain Monkey, stubs the WordPress helpers every test needs, and
 * provides an in-memory options table.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase {

	/**
	 * Fake wp_options table.
	 *
	 * @var array<string, mixed>
	 */
	protected array $options = array();

	/**
	 * The autoload flag passed the last time each option was saved.
	 *
	 * @var array<string, mixed>
	 */
	protected array $autoload = array();

	protected function setUp(): void {
		parent::setUp();

		Monkey\setUp();
		$this->stub_wordpress();
		$this->fake_options();
	}

	protected function tearDown(): void {
		// Count Mockery expectations (such as "never called") as assertions.
		$this->addToAssertionCount( \Mockery::getContainer()->mockery_getExpectationCount() );

		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Simple, faithful stand-ins for WordPress functions the plugin calls.
	 */
	private function stub_wordpress(): void {
		Functions\stubTranslationFunctions();

		Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof \WP_Error );
		Functions\when( 'trailingslashit' )->alias( static fn( $value ): string => rtrim( (string) $value, '/\\' ) . '/' );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component = -1 ) => parse_url( (string) $url, (int) $component ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ): string => trim( strip_tags( (string) $value ) ) );
		Functions\when( 'wp_html_excerpt' )->alias( static fn( $text, $length, $more = '' ): string => strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false );
		Functions\when( 'get_status_header_desc' )->alias( static fn( $code ): string => (string) $code );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['response']['code'] ?? '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response['body'] ?? '' );
	}

	/**
	 * Backs get_option(), update_option() and delete_option() with $this->options.
	 */
	private function fake_options(): void {
		Functions\when( 'get_option' )->alias(
			fn( string $name, $default = false ) => $this->options[ $name ] ?? $default
		);

		Functions\when( 'update_option' )->alias(
			function ( string $name, $value, $autoload = null ): bool {
				// Like WordPress, report false when nothing changed.
				if ( array_key_exists( $name, $this->options ) && $this->options[ $name ] === $value ) {
					return false;
				}

				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;

				return true;
			}
		);

		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ], $this->autoload[ $name ] );

				return true;
			}
		);
	}
}
