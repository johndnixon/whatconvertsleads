/**
 * Date helpers for the Leads screen.
 *
 * The date range is whole days in UTC, because that is how WhatConverts counts
 * them. Times shown in the table are in the visitor's own time zone.
 */
import { _n, __, sprintf } from '@wordpress/i18n';

const DAY_MS = 24 * 60 * 60 * 1000;

/**
 * Today's date in UTC, as YYYY-MM-DD. Kept in one place so tests can replace it.
 *
 * @return {string} The date.
 */
export function todayUtc() {
	return new Date().toISOString().slice( 0, 10 );
}

/**
 * @param {string} isoDate YYYY-MM-DD.
 * @param {number} days    Days to add; negative to go back.
 * @return {string} The new date, as YYYY-MM-DD.
 */
export function addDays( isoDate, days ) {
	return new Date( Date.parse( `${ isoDate }T00:00:00Z` ) + days * DAY_MS )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * The last N days, ending today and counting today.
 *
 * @param {number} days How many days.
 * @return {{start: string, end: string}} The range.
 */
export function presetRange( days ) {
	const end = todayUtc();

	return { start: addDays( end, -( days - 1 ) ), end };
}

/**
 * A lead's creation time in the visitor's own time zone. Falls back to the
 * original text if it is not a date.
 *
 * @param {string} iso A UTC timestamp such as 2026-12-17T21:39:39Z.
 * @return {string} Readable date and time.
 */
export function formatLeadDate( iso ) {
	const date = new Date( iso );

	if ( Number.isNaN( date.getTime() ) ) {
		return iso;
	}

	return date.toLocaleString( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );
}

/**
 * How long ago something happened, in plain words.
 *
 * @param {string} iso A UTC timestamp.
 * @param {number} now The current time in milliseconds.
 * @return {string} For example "just now" or "3 minutes ago".
 */
export function formatAge( iso, now ) {
	const then = Date.parse( iso );

	if ( Number.isNaN( then ) ) {
		return '';
	}

	const minutes = Math.floor( Math.max( 0, now - then ) / 60000 );

	if ( minutes < 1 ) {
		return __( 'just now', 'whatconvertsleads' );
	}

	if ( minutes < 60 ) {
		return sprintf(
			/* translators: %d: number of minutes. */
			_n(
				'%d minute ago',
				'%d minutes ago',
				minutes,
				'whatconvertsleads'
			),
			minutes
		);
	}

	const hours = Math.floor( minutes / 60 );

	return sprintf(
		/* translators: %d: number of hours. */
		_n( '%d hour ago', '%d hours ago', hours, 'whatconvertsleads' ),
		hours
	);
}
