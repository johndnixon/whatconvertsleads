<?php
/**
 * Counts failures for the "flaky" demo scenario.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a demo scenario fail a set number of times in a row and then work, so
 * the retry queue can be watched doing its job.
 *
 * Each call to should_fail() is one attempt. The first $times attempts fail;
 * the next one works and starts the count again, so a second submission fails
 * the same number of times.
 *
 * Only demo mode uses this class. The count is one number in one option. It is
 * removed when the admin disconnects (see register()) and on uninstall.
 */
final class DemoFailures {

	public const OPTION = 'whatcleads_demo_failures';

	/**
	 * Hooks the cleanup that runs when the admin disconnects.
	 */
	public function register(): void {
		add_action( 'whatcleads_disconnected', array( $this, 'clear' ) );
	}

	/**
	 * Whether this attempt should fail.
	 *
	 * @param int $times How many attempts in a row fail before one works. Zero or less never fails.
	 */
	public function should_fail( int $times ): bool {
		$count = $this->count();

		if ( $count < $times ) {
			update_option( self::OPTION, $count + 1, false );

			return true;
		}

		// This attempt works. Start counting again.
		delete_option( self::OPTION );

		return false;
	}

	/**
	 * Starts the count again.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Failures so far. WordPress hands numbers back from the database as text,
	 * so this accepts "2" as well as 2, and treats anything else as zero.
	 */
	private function count(): int {
		$stored = get_option( self::OPTION, 0 );

		return is_numeric( $stored ) ? max( 0, (int) $stored ) : 0;
	}
}
