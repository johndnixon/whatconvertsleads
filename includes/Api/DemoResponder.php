<?php
/**
 * Answers WhatConverts API requests from bundled sample data.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Used instead of the network when demo mode is on (see Settings::DEMO_TOKEN).
 *
 * Returns the same array shape as wp_remote_request(), so the API client
 * parses a demo response exactly like a live one. Only the endpoints this
 * plugin uses are supported: GET /leads and POST /leads.
 *
 * It is deliberately a little strict about parameters (types, ranges, formats)
 * so that mistakes in the client show up in demo mode. The real API's exact
 * validation is not documented, so treat the messages as samples.
 */
final class DemoResponder {

	private const SECONDS_PER_DAY  = 86400;
	private const DEFAULT_PER_PAGE = 25;
	private const MAX_PER_PAGE     = 2500;
	private const MAX_RANGE_DAYS   = 400;
	private const DATETIME_FORMAT  = 'Y-m-d\TH:i:s\Z';

	/**
	 * Request value => label the API returns in a lead's lead_type.
	 */
	private const LEAD_TYPES = array(
		'appointment'  => 'Appointment',
		'chat'         => 'Chat',
		'email'        => 'Email',
		'event'        => 'Event',
		'other'        => 'Other',
		'phone_call'   => 'Phone Call',
		'text_message' => 'Text Message',
		'transaction'  => 'Transaction',
		'web_form'     => 'Web Form',
	);

	/**
	 * Folder holding the demo data files.
	 *
	 * @var string
	 */
	private string $data_dir;

	/**
	 * Fixed time for tests, or null to use the real time.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Where leads created in demo mode are kept so they can be listed. Null
	 * means nothing is kept: a created lead is returned and then forgotten.
	 *
	 * @var DemoLeads|null
	 */
	private ?DemoLeads $created;

	/**
	 * Counts failures for scenarios that fail only a few times (see
	 * DemoFailures). Null means such a scenario fails every time.
	 *
	 * @var DemoFailures|null
	 */
	private ?DemoFailures $failures;

	/**
	 * Decoded data files, keyed by file name.
	 *
	 * @var array<string, array<mixed>>
	 */
	private array $files = array();

	/**
	 * Creates the demo responder.
	 *
	 * @param string            $data_dir Folder holding leads.json and scenarios.json. Defaults to the plugin's demo-data folder.
	 * @param int|null          $now      Unix timestamp to treat as "now". Only tests need to set this.
	 * @param DemoLeads|null    $created  Keeps created leads, so GET /leads lists them. Without it they are not kept.
	 * @param DemoFailures|null $failures Counts failures for the "flaky" scenario. Without it that scenario fails every time.
	 */
	public function __construct( string $data_dir = '', ?int $now = null, ?DemoLeads $created = null, ?DemoFailures $failures = null ) {
		$this->data_dir = '' !== $data_dir ? rtrim( $data_dir, '/\\' ) . '/' : WHATCLEADS_DIR . 'demo-data/';
		$this->now      = $now;
		$this->created  = $created;
		$this->failures = $failures;
	}

	/**
	 * Answers one request.
	 *
	 * @param string               $method   HTTP method.
	 * @param string               $path     Endpoint relative to the base URL, for example "leads".
	 * @param array<string, mixed> $params   Query args for GET, form fields for POST.
	 * @param string               $scenario Demo scenario name, or '' for normal sample data.
	 * @return array<string, mixed>|\WP_Error A wp_remote_request()-shaped response, or a WP_Error for a transport failure.
	 */
	public function respond( string $method, string $path, array $params = array(), string $scenario = '' ): array|\WP_Error {
		$method = strtoupper( $method );
		$path   = trim( $path, '/' );

		if ( '' !== $scenario ) {
			$failure = $this->scenario_response( $scenario, $method, $path );

			// Null: this request is not affected, or the scenario lets it through this time.
			if ( null !== $failure ) {
				return $failure;
			}
		}

		if ( 'leads' === $path && 'GET' === $method ) {
			return $this->list_leads( $params );
		}

		if ( 'leads' === $path && 'POST' === $method ) {
			return $this->create_lead( $params );
		}

		return $this->error( 404, 'This endpoint is not available in demo mode.' );
	}

	/**
	 * Answers a request with the failure a scenario describes.
	 *
	 * Most scenarios fail every request. One with "fail_times" fails only the
	 * request named in "applies_to" (such as "POST leads"), that many times in a
	 * row, and lets everything else through.
	 *
	 * @param string $scenario Scenario name, a key in scenarios.json.
	 * @param string $method   HTTP method, in capitals.
	 * @param string $path     Endpoint, without slashes at the ends.
	 * @return array<string, mixed>|\WP_Error|null The failure, or null to answer the request normally.
	 */
	private function scenario_response( string $scenario, string $method, string $path ): array|\WP_Error|null {
		$scenarios = $this->load( 'scenarios.json' );

		if ( $scenarios instanceof \WP_Error ) {
			return $scenarios;
		}

		if ( ! isset( $scenarios[ $scenario ] ) || ! is_array( $scenarios[ $scenario ] ) ) {
			return $this->error(
				400,
				sprintf(
					'Unknown demo scenario "%1$s". Valid scenarios: %2$s.',
					$scenario,
					implode( ', ', array_keys( $scenarios ) )
				)
			);
		}

		$definition = $scenarios[ $scenario ];

		if ( isset( $definition['fail_times'] ) ) {
			$request    = $method . ' ' . $path;
			$applies_to = $definition['applies_to'] ?? '';

			if ( $request !== $applies_to ) {
				return null;
			}

			if ( null !== $this->failures && ! $this->failures->should_fail( (int) $definition['fail_times'] ) ) {
				return null;
			}
		}

		// A transport failure, such as a timeout, has no HTTP response at all.
		if ( isset( $definition['wp_error'] ) && is_array( $definition['wp_error'] ) ) {
			return new \WP_Error(
				(string) ( $definition['wp_error']['code'] ?? 'http_request_failed' ),
				(string) ( $definition['wp_error']['message'] ?? 'The request failed.' )
			);
		}

		return $this->response( (int) ( $definition['status'] ?? 500 ), (array) ( $definition['body'] ?? array() ) );
	}

	/**
	 * GET /leads: filters, orders and paginates the sample leads.
	 *
	 * Like the real API, with no dates it returns only today's leads.
	 * Assumptions: a date-only end_date includes that whole day (the docs do not
	 * say, so the plugin itself sends full times and does not rely on this), and a
	 * page past the end returns an empty list.
	 *
	 * @param array<string, mixed> $params Query args.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function list_leads( array $params ): array|\WP_Error {
		$per_page = $this->int_param( $params, 'leads_per_page', self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE );
		if ( null === $per_page ) {
			return $this->error( 400, 'The leads_per_page parameter must be a number between 1 and ' . self::MAX_PER_PAGE . '.' );
		}

		$page = $this->int_param( $params, 'page_number', 1, 1, PHP_INT_MAX );
		if ( null === $page ) {
			return $this->error( 400, 'The page_number parameter must be a number of 1 or more.' );
		}

		$today = $this->day_start( $this->now() );
		$start = $today;
		$end   = $today + self::SECONDS_PER_DAY - 1;

		if ( isset( $params['start_date'] ) && '' !== $params['start_date'] ) {
			$start = $this->parse_date( (string) $params['start_date'], false );
			if ( null === $start ) {
				return $this->error( 400, 'The start_date parameter must be an ISO 8601 date or date/time in UTC, such as 2026-12-10 or 2026-12-10T00:00:00Z.' );
			}
		}

		if ( isset( $params['end_date'] ) && '' !== $params['end_date'] ) {
			$end = $this->parse_date( (string) $params['end_date'], true );
			if ( null === $end ) {
				return $this->error( 400, 'The end_date parameter must be an ISO 8601 date or date/time in UTC, such as 2026-12-17 or 2026-12-17T23:59:59Z.' );
			}
		}

		if ( $end < $start ) {
			return $this->error( 400, 'The end_date must not be before the start_date.' );
		}

		if ( (int) ceil( ( $end - $start ) / self::SECONDS_PER_DAY ) > self::MAX_RANGE_DAYS ) {
			return $this->error( 400, 'The date range can include up to ' . self::MAX_RANGE_DAYS . ' days.' );
		}

		$type = isset( $params['lead_type'] ) ? (string) $params['lead_type'] : '';
		if ( '' !== $type && ! isset( self::LEAD_TYPES[ $type ] ) ) {
			return $this->error( 400, 'The lead_type parameter must be one of: ' . implode( ', ', array_keys( self::LEAD_TYPES ) ) . '.' );
		}

		$status = isset( $params['lead_status'] ) ? (string) $params['lead_status'] : '';
		if ( '' !== $status && ! in_array( $status, array( 'repeat', 'unique' ), true ) ) {
			return $this->error( 400, 'The lead_status parameter must be repeat or unique.' );
		}

		$order = isset( $params['order'] ) ? (string) $params['order'] : 'desc';
		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			return $this->error( 400, 'The order parameter must be asc or desc.' );
		}

		$data = $this->load( 'leads.json' );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}

		$profile = is_array( $data['profile'] ?? null ) ? $data['profile'] : array();
		$matches = array();

		// The sample leads, then any created in demo mode.
		$rows = array_merge( (array) ( $data['leads'] ?? array() ), null === $this->created ? array() : $this->created->all() );

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$timestamp = $this->timestamp_for( $row );

			if ( $timestamp < $start || $timestamp > $end ) {
				continue;
			}

			if ( '' !== $type && ( $row['lead_type'] ?? '' ) !== self::LEAD_TYPES[ $type ] ) {
				continue;
			}

			if ( '' !== $status && strtolower( (string) ( $row['lead_status'] ?? '' ) ) !== $status ) {
				continue;
			}

			$matches[] = array( $timestamp, $row );
		}

		// Newest first (or oldest first), and for leads from the same second the
		// higher lead_id counts as newer, so the order is always the same.
		usort(
			$matches,
			static function ( array $a, array $b ) use ( $order ): int {
				$compare = array( $a[0], (int) ( $a[1]['lead_id'] ?? 0 ) ) <=> array( $b[0], (int) ( $b[1]['lead_id'] ?? 0 ) );

				return 'asc' === $order ? $compare : -$compare;
			}
		);

		$total = count( $matches );
		$slice = array_slice( $matches, ( $page - 1 ) * $per_page, $per_page );

		$leads = array();
		foreach ( $slice as list( $timestamp, $row ) ) {
			$leads[] = $this->build_lead( $row, $profile, $timestamp );
		}

		return $this->response(
			200,
			array(
				'page_number'    => $page,
				'leads_per_page' => $per_page,
				'total_pages'    => (int) ceil( $total / $per_page ),
				'total_leads'    => $total,
				'leads'          => $leads,
			)
		);
	}

	/**
	 * POST /leads: validates the fields we send and returns a lead, shaped like the docs' example response.
	 *
	 * With a DemoLeads store, the lead is kept (without anything the visitor
	 * typed) so it shows up in GET /leads, and gets the next ID. Without one,
	 * nothing is kept and the ID is derived from the submitted data, which keeps
	 * it stable for the same submission.
	 *
	 * @param array<string, mixed> $params Form fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function create_lead( array $params ): array|\WP_Error {
		$type = isset( $params['lead_type'] ) ? (string) $params['lead_type'] : '';
		if ( '' === $type ) {
			return $this->error( 400, 'The lead_type parameter is required.' );
		}

		if ( ! isset( self::LEAD_TYPES[ $type ] ) ) {
			return $this->error( 400, 'The lead_type parameter must be one of: ' . implode( ', ', array_keys( self::LEAD_TYPES ) ) . '.' );
		}

		if ( ! isset( $params['send_notification'] ) || ! in_array( $params['send_notification'], array( 'true', 'false', true, false ), true ) ) {
			return $this->error( 400, 'The send_notification parameter is required and must be true or false.' );
		}

		$created = $this->now();
		if ( isset( $params['date_created'] ) && '' !== $params['date_created'] ) {
			$created = $this->parse_datetime( (string) $params['date_created'] );
			if ( null === $created ) {
				return $this->error( 400, 'The date_created parameter must be an ISO 8601 date/time in UTC, such as 2026-12-10T00:00:00Z.' );
			}
		}

		$email = isset( $params['email_address'] ) ? (string) $params['email_address'] : '';
		if ( '' !== $email && ! is_email( $email ) ) {
			return $this->error( 400, 'The email_address parameter is not a valid email address.' );
		}

		$phone = isset( $params['phone_number'] ) ? (string) $params['phone_number'] : '';
		if ( '' !== $phone && 1 !== preg_match( '/^\+[1-9]\d{6,14}$/', $phone ) ) {
			return $this->error( 400, 'The phone_number parameter must be in E.164 format, such as +12025550143.' );
		}

		if ( isset( $params['additional_fields'] ) && ! is_array( $params['additional_fields'] ) ) {
			return $this->error( 400, 'The additional_fields parameter must be an array.' );
		}

		$profile = $this->load( 'leads.json' );
		$profile = ( is_array( $profile ) && is_array( $profile['profile'] ?? null ) ) ? $profile['profile'] : array();

		// Echo back the lead fields we were given. These only steer the request
		// itself (or, for the cookie, are read by the real API), so they are not
		// part of the lead.
		$echo = array_diff_key(
			$params,
			array_flip( array( 'profile_id', 'send_notification', 'lead_type', 'date_created', 'wc_client_current', 'form_name' ) )
		);

		$date = gmdate( self::DATETIME_FORMAT, $created );

		$kept_id = null;
		if ( null !== $this->created ) {
			$kept_id = $this->created->add(
				array(
					'created_ts'  => $created,
					'lead_type'   => self::LEAD_TYPES[ $type ],
					'lead_status' => 'Unique',
					'lead_source' => $this->attribution( $params, 'lead_source', '(direct)' ),
					'lead_medium' => $this->attribution( $params, 'lead_medium', '(none)' ),
					'spam'        => false,
					'duplicate'   => false,
				)
			);
		}

		$lead = array_merge(
			$profile,
			array(
				'lead_id'      => $kept_id ?? 920000 + ( crc32( (string) wp_json_encode( $params ) ) % 80000 ),
				'lead_type'    => self::LEAD_TYPES[ $type ],
				'lead_status'  => 'Unique',
				'date_created' => $date,
				'spam'         => false,
				'duplicate'    => false,
			),
			$echo
		);

		if ( '' !== $email ) {
			$lead['contact_email_address'] = $email;
		}

		if ( '' !== $phone ) {
			$lead['contact_phone_number'] = $phone;
		}

		$lead['last_updated'] = $date;

		return $this->response( 200, $lead );
	}

	/**
	 * A source or medium from the request, or a default. Cut to a sensible length.
	 *
	 * @param array<string, mixed> $params  Form fields.
	 * @param string               $key     lead_source or lead_medium.
	 * @param string               $fallback Used when the request has none.
	 */
	private function attribution( array $params, string $key, string $fallback ): string {
		$value = isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ? trim( (string) $params[ $key ] ) : '';

		return '' === $value ? $fallback : substr( $value, 0, 100 );
	}

	/**
	 * Turns a stored template into a lead as the API returns it.
	 *
	 * The data file keeps date_created and last_updated as null placeholders so
	 * the keys stay in the documented order; the real values are filled in here.
	 *
	 * @param array<string, mixed> $row       Template from leads.json.
	 * @param array<string, mixed> $profile   Account and profile details.
	 * @param int                  $timestamp When the lead was created.
	 * @return array<string, mixed>
	 */
	private function build_lead( array $row, array $profile, int $timestamp ): array {
		unset( $row['days_ago'], $row['time'], $row['created_ts'] );

		$date = gmdate( self::DATETIME_FORMAT, $timestamp );

		$lead                 = array_merge( $profile, $row );
		$lead['date_created'] = $date;
		$lead['last_updated'] = $date;

		return $lead;
	}

	/**
	 * When a stored lead "happened", relative to now, so sample data never goes stale.
	 *
	 * @param array<string, mixed> $row Template from leads.json.
	 */
	private function timestamp_for( array $row ): int {
		// Leads created in demo mode carry their own time.
		if ( isset( $row['created_ts'] ) ) {
			return (int) $row['created_ts'];
		}

		$parts = array_map( 'intval', explode( ':', (string) ( $row['time'] ?? '00:00:00' ) ) );

		$timestamp = $this->day_start( $this->now() )
			- ( (int) ( $row['days_ago'] ?? 0 ) * self::SECONDS_PER_DAY )
			+ ( $parts[0] ?? 0 ) * 3600
			+ ( $parts[1] ?? 0 ) * 60
			+ ( $parts[2] ?? 0 );

		// Never place a lead in the future (only possible for days_ago of 0).
		return $timestamp > $this->now() ? $timestamp - self::SECONDS_PER_DAY : $timestamp;
	}

	/**
	 * Parses a UTC date (start of day, or end of day when $is_end) or date/time.
	 *
	 * @param string $value  Value such as 2026-12-10 or 2026-12-10T00:00:00Z.
	 * @param bool   $is_end Whether a date-only value means the end of that day.
	 * @return int|null Unix timestamp, or null if the value is not valid.
	 */
	private function parse_date( string $value, bool $is_end ): ?int {
		$value = trim( $value );

		$date = $this->parse_strict( '!Y-m-d', $value );
		if ( null !== $date ) {
			return $is_end ? $date + self::SECONDS_PER_DAY - 1 : $date;
		}

		return $this->parse_datetime( $value );
	}

	/**
	 * Parses a full UTC date/time such as 2026-12-10T00:00:00Z.
	 *
	 * @param string $value Value to parse.
	 * @return int|null Unix timestamp, or null if the value is not valid.
	 */
	private function parse_datetime( string $value ): ?int {
		return $this->parse_strict( '!' . self::DATETIME_FORMAT, trim( $value ) );
	}

	/**
	 * Parses a value in exactly one format, rejecting overflow such as 2026-02-31.
	 *
	 * @param string $format PHP date format, starting with "!" so unset fields are zero.
	 * @param string $value  Value to parse.
	 * @return int|null Unix timestamp, or null if the value is not valid.
	 */
	private function parse_strict( string $format, string $value ): ?int {
		$parsed = \DateTimeImmutable::createFromFormat( $format, $value, new \DateTimeZone( 'UTC' ) );

		if ( false === $parsed || $parsed->format( ltrim( $format, '!' ) ) !== $value ) {
			return null;
		}

		return $parsed->getTimestamp();
	}

	/**
	 * Reads a whole-number parameter. A missing or empty one gives the default.
	 *
	 * @param array<string, mixed> $params  Request params.
	 * @param string               $key     Parameter name.
	 * @param int                  $fallback Value when absent.
	 * @param int                  $min     Smallest allowed value.
	 * @param int                  $max     Largest allowed value.
	 * @return int|null The value, or null if it is present but invalid.
	 */
	private function int_param( array $params, string $key, int $fallback, int $min, int $max ): ?int {
		if ( ! isset( $params[ $key ] ) || '' === $params[ $key ] ) {
			return $fallback;
		}

		$value = $params[ $key ];

		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return null;
		}

		$value = (int) $value;

		return ( $value < $min || $value > $max ) ? null : $value;
	}

	/**
	 * Midnight UTC at the start of the day containing a timestamp.
	 *
	 * @param int $timestamp Unix timestamp.
	 */
	private function day_start( int $timestamp ): int {
		return $timestamp - ( $timestamp % self::SECONDS_PER_DAY );
	}

	/**
	 * The current time, or the fixed time given to the constructor.
	 */
	private function now(): int {
		return $this->now ?? time();
	}

	/**
	 * Reads and decodes one of the demo data files.
	 *
	 * @param string $file File name inside the demo data folder.
	 * @return array<mixed>|\WP_Error
	 */
	private function load( string $file ): array|\WP_Error {
		if ( isset( $this->files[ $file ] ) ) {
			return $this->files[ $file ];
		}

		$path = $this->data_dir . $file;
		$json = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file, not a remote URL.
		$data = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'whatcleads_demo_data_unreadable', sprintf( 'Demo data file "%s" is missing or is not valid JSON.', $file ) );
		}

		$this->files[ $file ] = $data;

		return $data;
	}

	/**
	 * An error response with an error_message body, like the real API's.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Description for error_message.
	 * @return array<string, mixed>
	 */
	private function error( int $status, string $message ): array {
		return $this->response( $status, array( 'error_message' => $message ) );
	}

	/**
	 * Builds a response in the shape wp_remote_request() returns.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Data to encode as the JSON body.
	 * @return array<string, mixed>
	 */
	private function response( int $status, array $body ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json; charset=utf-8' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
