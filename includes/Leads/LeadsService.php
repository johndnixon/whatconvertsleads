<?php
/**
 * Fetches leads for the Leads screen, with caching.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Leads;

use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Gets one page of leads for a date range, from the cache when it can.
 *
 * - The range is whole days in UTC, 7 days ending today by default. The API
 *   allows at most 400 days.
 * - Each page of each range is cached on its own as a transient, so paging back
 *   and forth does not call the API again.
 * - Only the fields the Leads table shows are kept. WhatConverts returns many
 *   more per lead (names, emails, phone numbers); leaving them out keeps that
 *   personal data out of the database and out of the browser.
 * - Errors are never cached.
 * - The cache is cleared when the credentials change, on Disconnect, when a new
 *   lead is created (so a form submission shows up at once), and by flush(). It
 *   also expires on its own (see cache_ttl()).
 * - Refresh fetches the page on screen again and drops every other cached page,
 *   but only when the fetch worked. A failed refresh changes nothing.
 */
final class LeadsService {

	/**
	 * Option holding the names of the transients we made, so they can be removed
	 * even when WordPress keeps transients in an object cache instead of the
	 * database (where they cannot be found by name pattern).
	 */
	public const KEY_INDEX_OPTION = 'whatcleads_cache_keys';

	public const DEFAULT_RANGE_DAYS = 7;

	/**
	 * The API's limit for one request, counting both end dates.
	 */
	public const MAX_RANGE_DAYS = 400;

	public const DEFAULT_PER_PAGE = 25;

	public const MAX_PER_PAGE = 100;

	/**
	 * Most cached pages kept at once. The oldest go first.
	 */
	private const MAX_CACHED_PAGES = 100;

	/**
	 * Start of every transient name this class makes. Uninstall removes any
	 * left over by this prefix, in case the index above was lost.
	 */
	public const KEY_PREFIX = 'whatcleads_leads_';

	/**
	 * The only lead fields kept and sent to the browser.
	 */
	private const COLUMNS = array( 'date_created', 'lead_type', 'lead_source', 'lead_status' );

	/**
	 * Columns whose value is one of a fixed set of words. The API's table gives
	 * them in snake case (web_form, repeat) but its own example shows them
	 * written out (Phone Call, Repeat), so both are accepted.
	 */
	private const LABEL_COLUMNS = array( 'lead_type', 'lead_status' );

	/**
	 * The WhatConverts API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Fixed time for tests, or null to use the real time.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Creates the leads service.
	 *
	 * @param Client   $client   The API client.
	 * @param Settings $settings Saved credentials, whose token keys the cache.
	 * @param int|null $now      Unix time to treat as "now". Null means the real time; tests pass a fixed one.
	 */
	public function __construct( Client $client, Settings $settings, ?int $now = null ) {
		$this->client   = $client;
		$this->settings = $settings;
		$this->now      = $now;
	}

	/**
	 * Clears the cache when the credentials change or are removed.
	 */
	public function register(): void {
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'flush' ) );
		add_action( 'whatcleads_disconnected', array( $this, 'flush' ) );
		add_action( 'whatcleads_lead_created', array( $this, 'flush' ) );
	}

	/**
	 * One page of leads.
	 *
	 * @param array<string, mixed> $params  Optional start_date and end_date (Y-m-d, UTC), page_number and leads_per_page.
	 * @param bool                 $refresh True to skip the cache and fetch again.
	 * @return array<string, mixed>|\WP_Error leads, page_number, leads_per_page, total_pages, total_leads, range and cache.
	 */
	public function get_page( array $params = array(), bool $refresh = false ) {
		$query = $this->normalize( $params );

		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$key = $this->cache_key( $query );

		if ( ! $refresh ) {
			$entry = get_transient( $key );

			if ( $this->is_valid_entry( $entry ) ) {
				return $this->present( $entry, $query, true );
			}
		}

		// The API takes a date, or a date and time. It does not say whether a
		// date on its own as end_date includes that day's leads or stops at its
		// first second. Times for both ends mean the same thing either way: the
		// whole of the first day to the whole of the last day, in UTC.
		$response = $this->client->get_leads(
			array(
				'start_date'     => $query['start_date'] . 'T00:00:00Z',
				'end_date'       => $query['end_date'] . 'T23:59:59Z',
				'leads_per_page' => $query['leads_per_page'],
				'page_number'    => $query['page_number'],
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$ttl   = $this->cache_ttl();
		$entry = array(
			'fetched_at'     => $this->now(),
			'ttl'            => $ttl,
			'page_number'    => (int) ( $response['page_number'] ?? $query['page_number'] ),
			'leads_per_page' => (int) ( $response['leads_per_page'] ?? $query['leads_per_page'] ),
			'total_pages'    => (int) ( $response['total_pages'] ?? 0 ),
			'total_leads'    => (int) ( $response['total_leads'] ?? 0 ),
			'leads'          => $this->reduce( $response['leads'] ),
		);

		if ( $refresh ) {
			// New leads shift every later row. Pages kept from before would no
			// longer line up with this one (a lead shown twice, or not at all),
			// so a refresh drops them all and keeps only the page just fetched.
			// Done after the fetch, so a failed refresh leaves the cache alone.
			self::flush();
		}

		if ( $ttl > 0 ) {
			set_transient( $key, $entry, $ttl );
			$this->remember( $key );
		}

		return $this->present( $entry, $query, false );
	}

	/**
	 * Removes every cached page. Static, so uninstall can call it without
	 * building the rest of the plugin.
	 */
	public static function flush(): void {
		$keys = get_option( self::KEY_INDEX_OPTION, array() );

		if ( is_array( $keys ) ) {
			foreach ( $keys as $key ) {
				delete_transient( (string) $key );
			}
		}

		delete_option( self::KEY_INDEX_OPTION );
	}

	/**
	 * The default range: the last 7 days, today included.
	 *
	 * @return array{start_date: string, end_date: string}
	 */
	public function default_range(): array {
		$today = gmdate( 'Y-m-d', $this->now() );

		return array(
			'start_date' => gmdate( 'Y-m-d', $this->now() - ( self::DEFAULT_RANGE_DAYS - 1 ) * 86400 ),
			'end_date'   => $today,
		);
	}

	/**
	 * Fills in defaults and checks the request.
	 *
	 * @param array<string, mixed> $params Raw request values.
	 * @return array{start_date: string, end_date: string, page_number: int, leads_per_page: int}|\WP_Error
	 */
	private function normalize( array $params ) {
		$default = $this->default_range();
		$start   = $this->blank_to_null( $params['start_date'] ?? null ) ?? $default['start_date'];
		$end     = $this->blank_to_null( $params['end_date'] ?? null ) ?? $default['end_date'];

		$start_time = $this->parse_date( $start );
		if ( null === $start_time ) {
			return $this->invalid( 'start_date', __( 'The start date must be a real date in the form YYYY-MM-DD.', 'whatconvertsleads' ) );
		}

		$end_time = $this->parse_date( $end );
		if ( null === $end_time ) {
			return $this->invalid( 'end_date', __( 'The end date must be a real date in the form YYYY-MM-DD.', 'whatconvertsleads' ) );
		}

		if ( $end_time < $start_time ) {
			return $this->invalid( 'end_date', __( 'The end date must not be before the start date.', 'whatconvertsleads' ) );
		}

		$days = (int) ( ( $end_time - $start_time ) / 86400 ) + 1;
		if ( $days > self::MAX_RANGE_DAYS ) {
			return $this->invalid(
				'start_date',
				sprintf(
					/* translators: %d: the largest number of days WhatConverts allows in one request. */
					__( 'WhatConverts allows a date range of up to %d days.', 'whatconvertsleads' ),
					self::MAX_RANGE_DAYS
				)
			);
		}

		$page = $this->whole_number( $params['page_number'] ?? null, 1, 1, PHP_INT_MAX );
		if ( null === $page ) {
			return $this->invalid( 'page_number', __( 'The page number must be 1 or more.', 'whatconvertsleads' ) );
		}

		$per_page = $this->whole_number( $params['leads_per_page'] ?? null, self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE );
		if ( null === $per_page ) {
			return $this->invalid(
				'leads_per_page',
				sprintf(
					/* translators: %d: the largest page size. */
					__( 'The page size must be between 1 and %d.', 'whatconvertsleads' ),
					self::MAX_PER_PAGE
				)
			);
		}

		return array(
			'start_date'     => $start,
			'end_date'       => $end,
			'page_number'    => $page,
			'leads_per_page' => $per_page,
		);
	}

	/**
	 * The transient name for one page of one range, for one account.
	 *
	 * The token is hashed in, so another account never sees this account's
	 * cached leads, and the token itself is never part of a database key.
	 *
	 * @param array<string, mixed> $query Normalized query.
	 */
	private function cache_key( array $query ): string {
		$identity = $this->settings->get_token() . '|' . implode( '|', array( $query['start_date'], $query['end_date'], $query['page_number'], $query['leads_per_page'] ) );

		return self::KEY_PREFIX . substr( hash( 'sha256', $identity ), 0, 40 );
	}

	/**
	 * How long a cached page is kept, in seconds. Zero or less turns caching off.
	 */
	private function cache_ttl(): int {
		/**
		 * Filters how long fetched leads are cached, in seconds.
		 *
		 * @param int $seconds Default: 10 minutes.
		 */
		return (int) apply_filters( 'whatcleads_leads_cache_ttl', 600 );
	}

	/**
	 * Keeps only the columns the table shows.
	 *
	 * @param array<int, mixed> $leads Leads as the API returned them.
	 * @return array<int, array<string, int|string>>
	 */
	private function reduce( array $leads ): array {
		$rows = array();

		foreach ( $leads as $lead ) {
			if ( ! is_array( $lead ) ) {
				continue;
			}

			$row = array( 'lead_id' => (int) ( $lead['lead_id'] ?? 0 ) );

			foreach ( self::COLUMNS as $column ) {
				$row[ $column ] = isset( $lead[ $column ] ) && is_scalar( $lead[ $column ] ) ? sanitize_text_field( (string) $lead[ $column ] ) : '';

				if ( in_array( $column, self::LABEL_COLUMNS, true ) ) {
					$row[ $column ] = $this->readable_label( $row[ $column ] );
				}
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Turns web_form into "Web form" and leaves "Web Form" as it is.
	 *
	 * @param string $value Lead type or status as the API wrote it.
	 */
	private function readable_label( string $value ): string {
		if ( 1 !== preg_match( '/^[a-z]+(?:_[a-z]+)*$/', $value ) ) {
			return $value;
		}

		return ucfirst( str_replace( '_', ' ', $value ) );
	}

	/**
	 * Adds the range and the cache details to what the screen receives.
	 *
	 * @param array<string, mixed> $entry Cached or fresh page.
	 * @param array<string, mixed> $query Normalized query.
	 * @param bool                 $hit   Whether it came from the cache.
	 * @return array<string, mixed>
	 */
	private function present( array $entry, array $query, bool $hit ): array {
		$fetched_at = (int) $entry['fetched_at'];
		$ttl        = (int) ( $entry['ttl'] ?? 0 );

		return array(
			'leads'          => $entry['leads'],
			'page_number'    => (int) $entry['page_number'],
			'leads_per_page' => (int) $entry['leads_per_page'],
			'total_pages'    => (int) $entry['total_pages'],
			'total_leads'    => (int) $entry['total_leads'],
			'range'          => array(
				'start_date' => $query['start_date'],
				'end_date'   => $query['end_date'],
			),
			'cache'          => array(
				'hit'        => $hit,
				'fetched_at' => gmdate( 'Y-m-d\TH:i:s\Z', $fetched_at ),
				'expires_at' => $ttl > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $fetched_at + $ttl ) : null,
			),
		);
	}

	/**
	 * Whether a transient value is a page we stored, not false or something odd.
	 *
	 * @param mixed $entry Value from get_transient().
	 */
	private function is_valid_entry( $entry ): bool {
		return is_array( $entry )
			&& isset( $entry['fetched_at'], $entry['page_number'], $entry['leads_per_page'], $entry['total_pages'], $entry['total_leads'] )
			&& isset( $entry['leads'] ) && is_array( $entry['leads'] );
	}

	/**
	 * Records a cache key so flush() can find it, dropping the oldest when full.
	 *
	 * @param string $key Transient name.
	 */
	private function remember( string $key ): void {
		$keys = get_option( self::KEY_INDEX_OPTION, array() );
		$keys = is_array( $keys ) ? $keys : array();

		$keys   = array_values( array_diff( $keys, array( $key ) ) );
		$keys[] = $key;

		$excess = count( $keys ) - self::MAX_CACHED_PAGES;

		if ( $excess > 0 ) {
			foreach ( array_splice( $keys, 0, $excess ) as $oldest ) {
				delete_transient( (string) $oldest );
			}
		}

		update_option( self::KEY_INDEX_OPTION, $keys, false );
	}

	/**
	 * Unix time for the start of a Y-m-d date in UTC, or null if it is not a real date.
	 *
	 * @param string $date Date text.
	 */
	private function parse_date( string $date ): ?int {
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );

		// createFromFormat() quietly turns 2026-02-31 into March 3, so check it round-trips.
		if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return null;
		}

		return $parsed->getTimestamp();
	}

	/**
	 * A whole number in a range, the default when none was given, or null when invalid.
	 *
	 * @param mixed $value   Raw value.
	 * @param int   $fallback Used when the value is missing or blank.
	 * @param int   $min     Lowest allowed.
	 * @param int   $max     Highest allowed.
	 */
	private function whole_number( $value, int $fallback, int $min, int $max ): ?int {
		$value = $this->blank_to_null( $value );

		if ( null === $value ) {
			return $fallback;
		}

		$number = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => $min,
					'max_range' => $max,
				),
			)
		);

		return false === $number ? null : (int) $number;
	}

	/**
	 * Treats null and empty text as "not given".
	 *
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	private function blank_to_null( $value ) {
		return null === $value || '' === $value ? null : $value;
	}

	/**
	 * The current time as a Unix timestamp, or the fixed time given to the constructor.
	 */
	private function now(): int {
		return $this->now ?? time();
	}

	/**
	 * Builds a validation error for one field.
	 *
	 * @param string $field   Which request value was wrong.
	 * @param string $message What to tell the person.
	 */
	private function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'whatcleads_invalid_leads_query',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
