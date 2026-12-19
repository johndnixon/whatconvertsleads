<?php
/**
 * Leads created while demo mode is on, so they can show up in the Leads list.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the leads a demo-mode form submission "created", so the demo
 * responder can list them next to its sample leads. Without this, a submission
 * in demo mode would be accepted and then be nowhere to be seen.
 *
 * Only demo mode uses this class. The real API keeps real leads itself.
 *
 * What is kept: an ID, a time, the lead type and status, and the attribution
 * (source and medium). Nothing the visitor typed is kept, not even the name or
 * email, because the Leads screen shows none of it.
 *
 * Limits: the newest MAX_LEADS are kept. They are removed when the admin
 * disconnects (see register()) and on uninstall (the option).
 */
final class DemoLeads {

	public const OPTION = 'whatcleads_demo_leads';

	/**
	 * Most leads kept. The oldest go first.
	 */
	public const MAX_LEADS = 100;

	/**
	 * ID of the first lead made here. The sample leads use 910001 and up.
	 */
	public const FIRST_ID = 920001;

	/**
	 * Hooks the cleanup that runs when the admin disconnects.
	 */
	public function register(): void {
		add_action( 'whatcleads_disconnected', array( $this, 'clear' ) );
	}

	/**
	 * Stores a lead and gives it the next ID.
	 *
	 * @param array<string, mixed> $row The lead's fields. lead_id is set here.
	 * @return int The new lead's ID.
	 */
	public function add( array $row ): int {
		$state = $this->read();
		$id    = $state['next_id'];

		$row['lead_id']  = $id;
		$state['rows'][] = $row;
		$state['rows']   = array_slice( $state['rows'], -self::MAX_LEADS );

		update_option(
			self::OPTION,
			array(
				'next_id' => $id + 1,
				'rows'    => $state['rows'],
			),
			false
		);

		return $id;
	}

	/**
	 * Every stored lead, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return $this->read()['rows'];
	}

	/**
	 * Removes every stored lead. The next one starts again at FIRST_ID.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Reads the option, ignoring anything that is not the shape written here.
	 *
	 * @return array{next_id: int, rows: array<int, array<string, mixed>>}
	 */
	private function read(): array {
		$state = get_option( self::OPTION, array() );
		$rows  = array();

		if ( is_array( $state ) && is_array( $state['rows'] ?? null ) ) {
			foreach ( $state['rows'] as $row ) {
				if ( is_array( $row ) && isset( $row['lead_id'], $row['created_ts'] ) ) {
					$rows[] = $row;
				}
			}
		}

		$next = is_array( $state ) && isset( $state['next_id'] ) ? (int) $state['next_id'] : 0;

		return array(
			'next_id' => max( $next, self::FIRST_ID ),
			'rows'    => $rows,
		);
	}
}
