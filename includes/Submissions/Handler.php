<?php
/**
 * Takes a form submission and gets it to WhatConverts.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Submissions;

use WHATCLEADS\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The one place a submission is dealt with. The shortcode, the block and the
 * REST route all end up here, so they behave the same.
 *
 * In order:
 *
 * 1. Honeypot. A hidden field that people leave empty. If it is filled in, the
 *    submission is thrown away and the sender is told it worked, so a bot
 *    learns nothing.
 * 2. Rate limit per visitor (see RateLimiter).
 * 3. Cleaning and validation (see Fields). Problems are reported per field.
 * 4. Send to WhatConverts. If that fails for a reason that may pass (a
 *    temporary failure, or rejected credentials that the admin can fix) the
 *    submission goes into the retry queue (see Queue) and the visitor is told
 *    it worked, because from their side it did: nothing is lost.
 *
 * The visitor never sees anything from the API. Failures that waiting cannot
 * fix (a refused request, no credentials at all) give a plain "could not be
 * sent" error. They are an admin's problem, so the
 * whatcleads_submission_error action fires with the error code, and nothing
 * else, for logging or alerts. It carries no personal data.
 */
final class Handler {

	public const STATUS_SENT   = 'sent';
	public const STATUS_QUEUED = 'queued';

	public const ERROR_TOO_MANY = 'whatcleads_too_many_submissions';
	public const ERROR_FAILED   = 'whatcleads_submission_failed';

	/**
	 * The WhatConverts API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Keeps and resends submissions that could not be sent.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Limits how often one visitor can submit.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Creates the submission handler.
	 *
	 * @param Client      $client  Sends the lead.
	 * @param Queue       $queue   Holds it when sending fails for now.
	 * @param RateLimiter $limiter Limits each visitor.
	 */
	public function __construct( Client $client, Queue $queue, RateLimiter $limiter ) {
		$this->client  = $client;
		$this->queue   = $queue;
		$this->limiter = $limiter;
	}

	/**
	 * Deals with one submission.
	 *
	 * @param array<string, mixed> $input   What the browser sent.
	 * @param string               $visitor Identifies the visitor for the rate limit, such as an IP address.
	 * @return array{status: string, message: string}|\WP_Error On success the
	 *         status is STATUS_SENT or STATUS_QUEUED. Both carry the same message.
	 *         Errors carry data array( 'status' => HTTP status ), and 'fields'
	 *         for validation problems.
	 */
	public function submit( array $input, string $visitor ): array|\WP_Error {
		if ( $this->is_spam( $input ) ) {
			return $this->success( self::STATUS_SENT );
		}

		if ( ! $this->limiter->allow( $visitor ) ) {
			return new \WP_Error(
				self::ERROR_TOO_MANY,
				__( 'Too many submissions. Please wait a few minutes and try again.', 'whatconvertsleads' ),
				array( 'status' => 429 )
			);
		}

		$values = Fields::sanitize( $input );

		if ( is_wp_error( $values ) ) {
			return $values;
		}

		$fields = Fields::to_lead_fields( $values );
		$result = $this->client->create_lead( $fields );

		if ( ! is_wp_error( $result ) ) {
			return $this->success( self::STATUS_SENT );
		}

		$code = $result->get_error_code();

		if ( ! Queue::can_wait( $result ) ) {
			return $this->failure( $code, 502 );
		}

		$queued = $this->queue->enqueue( $fields, $code );

		if ( is_wp_error( $queued ) ) {
			return $this->failure( $queued->get_error_code(), 500 );
		}

		return $this->success( self::STATUS_QUEUED );
	}

	/**
	 * Whether the honeypot was filled in. Anything but an empty value counts,
	 * including a list, which a person's browser never sends.
	 *
	 * @param array<string, mixed> $input What the browser sent.
	 */
	private function is_spam( array $input ): bool {
		$trap = $input[ Fields::HONEYPOT_FIELD ] ?? '';

		if ( is_scalar( $trap ) ) {
			return '' !== trim( (string) $trap );
		}

		return null !== $trap;
	}

	/**
	 * Builds the answer for a submission that was accepted.
	 *
	 * @param string $status STATUS_SENT or STATUS_QUEUED.
	 * @return array{status: string, message: string}
	 */
	private function success( string $status ): array {
		return array(
			'status'  => $status,
			// The same words for both: the visitor's message is safe either way.
			'message' => __( 'Thank you. We have received your message.', 'whatconvertsleads' ),
		);
	}

	/**
	 * A plain error for the visitor. The real reason goes to the action only.
	 *
	 * @param string $reason Error code from the client or the queue.
	 * @param int    $status HTTP status to answer with.
	 */
	private function failure( string $reason, int $status ): \WP_Error {
		/**
		 * Fires when a submission could not be sent and will not be retried.
		 *
		 * @param string $reason The error code, such as whatcleads_auth_failed.
		 */
		do_action( 'whatcleads_submission_error', $reason );

		return new \WP_Error(
			self::ERROR_FAILED,
			__( 'Sorry, your message could not be sent. Please try again later.', 'whatconvertsleads' ),
			array( 'status' => $status )
		);
	}
}
