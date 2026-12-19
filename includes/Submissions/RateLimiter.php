<?php
/**
 * Limits how often one visitor can submit the form.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Submissions;

defined( 'ABSPATH' ) || exit;

/**
 * Allows a few submissions per visitor in a fixed window of time, so one
 * visitor cannot flood WhatConverts (or the retry queue) through the form.
 *
 * The form is public and has no nonce, because a nonce breaks on cached pages
 * and means nothing for logged-out visitors. The honeypot (see Handler) stops
 * simple bots, and this stops the rest from doing it in bulk.
 *
 * What is stored: one transient per visitor holding a count and a start time.
 * Its name is a salted hash of whatever the caller passes, which is normally
 * the visitor's IP address, so the address itself is never saved. It expires
 * with the window, 10 minutes by default.
 *
 * Limits: with a persistent object cache the transient lives there, and
 * without one it lives in the options table. The check is not atomic, so two
 * requests in the same instant can both get through. For this purpose that is
 * fine.
 */
final class RateLimiter {

	/**
	 * Most submissions per visitor per window.
	 */
	public const DEFAULT_LIMIT = 5;

	/**
	 * Length of the window in seconds.
	 */
	public const DEFAULT_WINDOW = 600;

	/**
	 * Start of every transient name this class makes. Uninstall removes them
	 * by this prefix.
	 */
	public const KEY_PREFIX = 'whatcleads_rl_';

	/**
	 * Fixed time for tests, or null to use the real time.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Creates the rate limiter.
	 *
	 * @param int|null $now Current Unix time. Tests set it.
	 */
	public function __construct( ?int $now = null ) {
		$this->now = $now;
	}

	/**
	 * Counts one submission from this visitor and says whether it may go ahead.
	 *
	 * Every call counts, whether or not the submission turns out to be valid,
	 * so a stream of bad submissions is limited too.
	 *
	 * @param string $visitor Anything that identifies the visitor, such as an IP address.
	 *                        An empty string means "unknown": nothing is limited.
	 * @return bool False when the visitor has used up their submissions.
	 */
	public function allow( string $visitor ): bool {
		if ( '' === $visitor ) {
			return true;
		}

		list( $limit, $window ) = $this->settings();

		$name  = self::KEY_PREFIX . substr( hash_hmac( 'sha256', $visitor, wp_salt() ), 0, 32 );
		$now   = $this->now ?? time();
		$state = get_transient( $name );

		$count = 0;
		$start = $now;

		if ( is_array( $state ) && isset( $state['count'], $state['start'] ) && (int) $state['start'] + $window > $now ) {
			$count = (int) $state['count'];
			$start = (int) $state['start'];
		}

		if ( $count >= $limit ) {
			return false;
		}

		// Keep the original start time, so the window does not slide forward.
		set_transient(
			$name,
			array(
				'count' => $count + 1,
				'start' => $start,
			),
			max( 1, $start + $window - $now )
		);

		return true;
	}

	/**
	 * The limit and the window, after the filter.
	 *
	 * Filter: whatcleads_submission_rate_limit, array( 'limit' => 5, 'window' => 600 ).
	 * Anything that is not a whole number above zero falls back to the default.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function settings(): array {
		$values = apply_filters(
			'whatcleads_submission_rate_limit',
			array(
				'limit'  => self::DEFAULT_LIMIT,
				'window' => self::DEFAULT_WINDOW,
			)
		);

		$limit  = is_array( $values ) ? (int) ( $values['limit'] ?? 0 ) : 0;
		$window = is_array( $values ) ? (int) ( $values['window'] ?? 0 ) : 0;

		return array(
			$limit > 0 ? $limit : self::DEFAULT_LIMIT,
			$window > 0 ? $window : self::DEFAULT_WINDOW,
		);
	}
}
