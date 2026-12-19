import {
	render,
	screen,
	waitFor,
	within,
	fireEvent,
	act,
} from '@testing-library/react';
import LeadsScreen from '../../src/leads/LeadsScreen';
import { formatLeadDate } from '../../src/leads/dates';

const SETTINGS_URL =
	'https://example.test/wp-admin/options-general.php?page=whatconvertsleads-settings';
const NOW = new Date( '2026-12-17T12:00:00Z' );

beforeEach( () => {
	// Fake only the clock, so "today" is fixed and everything else runs normally.
	jest.useFakeTimers( {
		now: NOW,
		doNotFake: [
			'hrtime',
			'nextTick',
			'performance',
			'queueMicrotask',
			'requestAnimationFrame',
			'cancelAnimationFrame',
			'requestIdleCallback',
			'cancelIdleCallback',
			'setImmediate',
			'clearImmediate',
			'setInterval',
			'clearInterval',
			'setTimeout',
			'clearTimeout',
		],
	} );
} );
afterEach( () => jest.useRealTimers() );

const lead = ( id, extra = {} ) => ( {
	lead_id: id,
	date_created: '2026-12-16T09:30:00Z',
	lead_type: 'Web Form',
	lead_source: 'google',
	lead_status: 'Unique',
	...extra,
} );
const pageOf = ( leads, over = {} ) => ( {
	leads,
	page_number: 1,
	leads_per_page: 25,
	total_pages: 1,
	total_leads: leads.length,
	range: { start_date: '2026-12-11', end_date: '2026-12-17' },
	cache: {
		hit: false,
		fetched_at: new Date( NOW.getTime() - 3 * 60000 ).toISOString(),
		expires_at: null,
	},
	...over,
} );
const restError = ( code, message, data = {} ) => ( { code, message, data } );

function setup( responses, { settingsUrl = SETTINGS_URL } = {} ) {
	const queue = [ ...responses ];
	const api = {
		getLeads: jest.fn( () => {
			const next = queue.length > 1 ? queue.shift() : queue[ 0 ];
			return next instanceof Error || ( next && next.__reject )
				? Promise.reject( next.__reject )
				: Promise.resolve( next );
		} ),
	};
	render( <LeadsScreen api={ api } settingsUrl={ settingsUrl } /> );
	return api;
}
const fail = ( error ) => ( { __reject: error } );
const click = async ( el ) =>
	act( async () => {
		fireEvent.click( el );
	} );
const type = async ( el, value ) =>
	act( async () => {
		fireEvent.change( el, { target: { value } } );
	} );
const shown = async ( text ) =>
	( await screen.findAllByText( text ) ).length > 0;

test( 'first load asks for no dates, so the server picks the default week', async () => {
	const api = setup( [ pageOf( [ lead( 1 ) ] ) ] );
	await screen.findByRole( 'table' );
	expect( api.getLeads ).toHaveBeenCalledTimes( 1 );
	expect( api.getLeads ).toHaveBeenCalledWith( {
		startDate: undefined,
		endDate: undefined,
		page: 1,
		refresh: false,
	} );
} );

test( 'shows the four columns, one row per lead, the date in local time and the UTC time as a tooltip', async () => {
	setup( [
		pageOf( [
			lead( 1 ),
			lead( 2, {
				lead_type: 'Phone Call',
				lead_source: '(direct)',
				lead_status: 'Repeat',
			} ),
		] ),
	] );
	const table = await screen.findByRole( 'table' );
	expect(
		within( table )
			.getAllByRole( 'columnheader' )
			.map( ( h ) => h.textContent )
	).toEqual( [ 'Date created', 'Lead type', 'Source', 'Status' ] );
	const rows = within( table ).getAllByRole( 'row' );
	expect( rows ).toHaveLength( 3 );
	const cells = within( rows[ 2 ] )
		.getAllByRole( 'cell' )
		.map( ( c ) => c.textContent );
	expect( cells ).toEqual( [
		formatLeadDate( '2026-12-16T09:30:00Z' ),
		'Phone Call',
		'(direct)',
		'Repeat',
	] );
	expect( within( rows[ 1 ] ).getAllByRole( 'cell' )[ 0 ] ).toHaveAttribute(
		'title',
		'2026-12-16T09:30:00Z'
	);
} );

test( 'the date boxes show the range the server used', async () => {
	setup( [ pageOf( [ lead( 1 ) ] ) ] );
	await screen.findByRole( 'table' );
	expect( screen.getByLabelText( 'From' ) ).toHaveValue( '2026-12-11' );
	expect( screen.getByLabelText( 'To' ) ).toHaveValue( '2026-12-17' );
} );

test( 'shows the count, how long ago it was fetched and whether the results were saved', async () => {
	const { unmount } = ( () => {
		setup( [ pageOf( [ lead( 1 ) ], { total_leads: 28 } ) ] );
		return { unmount() {} };
	} )();
	expect( await screen.findByText( '28 leads' ) ).toBeInTheDocument();
	expect( screen.getByText( 'Updated 3 minutes ago' ) ).toBeInTheDocument();
} );

test( 'saved results are labelled as such', async () => {
	setup( [
		pageOf( [ lead( 1 ) ], {
			cache: {
				hit: true,
				fetched_at: new Date( NOW.getTime() - 120000 ).toISOString(),
				expires_at: null,
			},
		} ),
	] );
	expect(
		await screen.findByText( 'Updated 2 minutes ago · saved results' )
	).toBeInTheDocument();
} );

test( 'a single lead says "1 lead"', async () => {
	setup( [ pageOf( [ lead( 1 ) ] ) ] );
	expect( await screen.findByText( '1 lead' ) ).toBeInTheDocument();
} );

test( 'two pages: page indicator, Previous disabled on the first, Next loads page 2 of the same range', async () => {
	const first = pageOf( [ lead( 1 ) ], { total_pages: 2, total_leads: 28 } );
	const second = pageOf( [ lead( 2, { lead_type: 'Chat' } ) ], {
		page_number: 2,
		total_pages: 2,
		total_leads: 28,
	} );
	const api = setup( [ first, second ] );
	await screen.findByRole( 'table' );
	expect( screen.getByText( 'Page 1 of 2' ) ).toBeInTheDocument();
	expect( screen.getByRole( 'button', { name: 'Previous' } ) ).toBeDisabled();
	await click( screen.getByRole( 'button', { name: 'Next' } ) );
	await screen.findByText( 'Page 2 of 2' );
	expect( api.getLeads ).toHaveBeenLastCalledWith( {
		startDate: '2026-12-11',
		endDate: '2026-12-17',
		page: 2,
		refresh: false,
	} );
	expect( screen.getByText( 'Chat' ) ).toBeInTheDocument();
	expect( screen.getByRole( 'button', { name: 'Next' } ) ).toBeDisabled();
	expect( screen.getByRole( 'button', { name: 'Previous' } ) ).toBeEnabled();
} );

test( 'one page: no pagination controls', async () => {
	setup( [ pageOf( [ lead( 1 ) ] ) ] );
	await screen.findByRole( 'table' );
	expect( screen.queryByRole( 'button', { name: 'Next' } ) ).toBeNull();
	expect( screen.queryByText( /Page 1 of/ ) ).toBeNull();
} );

test( 'changing the dates and applying asks for page 1 of the new range', async () => {
	const api = setup( [
		pageOf( [ lead( 1 ) ], { total_pages: 2 } ),
		pageOf( [ lead( 9 ) ], {
			range: { start_date: '2026-11-01', end_date: '2026-11-30' },
		} ),
	] );
	await screen.findByRole( 'table' );
	await type( screen.getByLabelText( 'From' ), '2026-11-01' );
	await type( screen.getByLabelText( 'To' ), '2026-11-30' );
	await click( screen.getByRole( 'button', { name: 'Apply' } ) );
	await waitFor( () =>
		expect( screen.getByLabelText( 'From' ) ).toHaveValue( '2026-11-01' )
	);
	expect( api.getLeads ).toHaveBeenLastCalledWith( {
		startDate: '2026-11-01',
		endDate: '2026-11-30',
		page: 1,
		refresh: false,
	} );
} );

test.each( [
	[ 7, '2026-12-11' ],
	[ 30, '2026-11-18' ],
	[ 90, '2026-09-19' ],
] )( 'Last %d days counts today and applies at once', async ( days, start ) => {
	const api = setup( [
		pageOf( [ lead( 1 ) ] ),
		pageOf( [ lead( 1 ) ], {
			range: { start_date: start, end_date: '2026-12-17' },
		} ),
	] );
	await screen.findByRole( 'table' );
	await click(
		screen.getByRole( 'button', { name: `Last ${ days } days` } )
	);
	await waitFor( () => expect( api.getLeads ).toHaveBeenCalledTimes( 2 ) );
	expect( api.getLeads ).toHaveBeenLastCalledWith( {
		startDate: start,
		endDate: '2026-12-17',
		page: 1,
		refresh: false,
	} );
} );

test( 'an end date before the start is caught without asking the server', async () => {
	const api = setup( [ pageOf( [ lead( 1 ) ] ) ] );
	await screen.findByRole( 'table' );
	await type( screen.getByLabelText( 'To' ), '2026-12-01' );
	await click( screen.getByRole( 'button', { name: 'Apply' } ) );
	expect(
		await shown( 'The end date must not be before the start date.' )
	).toBe( true );
	expect( api.getLeads ).toHaveBeenCalledTimes( 1 );
	expect( screen.getByRole( 'table' ) ).toBeInTheDocument();
} );

test( 'a blank date is caught without asking the server', async () => {
	const api = setup( [ pageOf( [ lead( 1 ) ] ) ] );
	await screen.findByRole( 'table' );
	await type( screen.getByLabelText( 'From' ), '' );
	await click( screen.getByRole( 'button', { name: 'Apply' } ) );
	expect( await shown( 'Choose a start and an end date.' ) ).toBe( true );
	expect( api.getLeads ).toHaveBeenCalledTimes( 1 );
} );

test( 'a date problem the server finds is shown and the table stays', async () => {
	setup( [
		pageOf( [ lead( 1 ) ] ),
		fail(
			restError(
				'whatcleads_invalid_leads_query',
				'WhatConverts allows a date range of up to 400 days.',
				{ status: 400, field: 'start_date' }
			)
		),
	] );
	await screen.findByRole( 'table' );
	await type( screen.getByLabelText( 'From' ), '2020-01-01' );
	await click( screen.getByRole( 'button', { name: 'Apply' } ) );
	expect(
		await shown( 'WhatConverts allows a date range of up to 400 days.' )
	).toBe( true );
	expect( screen.getByRole( 'table' ) ).toBeInTheDocument();
} );

test( 'Refresh asks for fresh data for the same page and range', async () => {
	const api = setup( [
		pageOf( [ lead( 1 ) ], { page_number: 1, total_pages: 2 } ),
		pageOf( [ lead( 2 ) ], { page_number: 2, total_pages: 2 } ),
		pageOf( [ lead( 3, { lead_type: 'Fresh' } ) ], {
			page_number: 2,
			total_pages: 2,
		} ),
	] );
	await screen.findByRole( 'table' );
	await click( screen.getByRole( 'button', { name: 'Next' } ) );
	await screen.findByText( 'Page 2 of 2' );
	await click( screen.getByRole( 'button', { name: 'Refresh' } ) );
	await screen.findByText( 'Fresh' );
	expect( api.getLeads ).toHaveBeenLastCalledWith( {
		startDate: '2026-12-11',
		endDate: '2026-12-17',
		page: 2,
		refresh: true,
	} );
} );

test( 'while loading, the controls are disabled', async () => {
	let finish;
	const api = {
		getLeads: jest.fn(
			() =>
				new Promise( ( resolve ) => {
					finish = resolve;
				} )
		),
	};
	render( <LeadsScreen api={ api } settingsUrl={ SETTINGS_URL } /> );
	expect( screen.getByRole( 'button', { name: 'Apply' } ) ).toBeDisabled();
	expect( screen.getByLabelText( 'From' ) ).toBeDisabled();
	await act( async () => finish( pageOf( [ lead( 1 ) ] ) ) );
	expect( screen.getByRole( 'button', { name: 'Apply' } ) ).toBeEnabled();
} );

test( 'no leads in the range shows a plain message, no table and no pagination', async () => {
	setup( [ pageOf( [], { total_pages: 0, total_leads: 0 } ) ] );
	expect(
		await screen.findByText( 'No leads in this date range.' )
	).toBeInTheDocument();
	expect( screen.queryByRole( 'table' ) ).toBeNull();
	expect( screen.getByText( '0 leads' ) ).toBeInTheDocument();
} );

test( 'if the results shrink and the current page vanishes, Refresh falls back to the last real page', async () => {
	const api = setup( [
		pageOf( [ lead( 1 ) ], { page_number: 3, total_pages: 3 } ),
		pageOf( [], { page_number: 3, total_pages: 2 } ),
		pageOf( [ lead( 7, { lead_type: 'Last page' } ) ], {
			page_number: 2,
			total_pages: 2,
		} ),
	] );
	await screen.findByRole( 'table' );
	await click( screen.getByRole( 'button', { name: 'Refresh' } ) );
	await screen.findByText( 'Last page' );
	expect( screen.getByText( 'Page 2 of 2' ) ).toBeInTheDocument();
	expect( api.getLeads ).toHaveBeenCalledTimes( 3 );
	expect( api.getLeads ).toHaveBeenNthCalledWith( 2, {
		startDate: '2026-12-11',
		endDate: '2026-12-17',
		page: 3,
		refresh: true,
	} );
	expect( api.getLeads ).toHaveBeenNthCalledWith( 3, {
		startDate: '2026-12-11',
		endDate: '2026-12-17',
		page: 2,
	} );
} );

test( 'nothing connected: says so and links to Settings, with no table', async () => {
	setup( [
		fail(
			restError(
				'whatcleads_not_configured',
				'Add your WhatConverts API token and secret in the plugin settings.',
				{ status: 400, retryable: false }
			)
		),
	] );
	expect(
		await shown(
			'Add your WhatConverts API token and secret in the plugin settings.'
		)
	).toBe( true );
	expect(
		screen.getByRole( 'link', { name: 'Go to Settings' } )
	).toHaveAttribute( 'href', SETTINGS_URL );
	expect( screen.queryByRole( 'table' ) ).toBeNull();
	expect( screen.queryByRole( 'button', { name: 'Refresh' } ) ).toBeNull();
} );

test( 'rejected credentials also link to Settings', async () => {
	setup( [
		fail(
			restError(
				'whatcleads_auth_failed',
				'WhatConverts rejected the credentials. Check your API token and secret.',
				{ status: 502, retryable: false }
			)
		),
	] );
	await shown( /WhatConverts rejected the credentials/ );
	expect(
		screen.getByRole( 'link', { name: 'Go to Settings' } )
	).toBeInTheDocument();
	expect( screen.queryByRole( 'button', { name: 'Try again' } ) ).toBeNull();
} );

test( 'a temporary failure offers Try again, which asks again', async () => {
	const api = setup( [
		fail(
			restError(
				'whatcleads_rate_limited',
				'WhatConverts is limiting requests. Try again in a moment.',
				{ status: 429, retryable: true }
			)
		),
		pageOf( [ lead( 1 ) ] ),
	] );
	await shown( /limiting requests/ );
	expect(
		screen.queryByRole( 'link', { name: 'Go to Settings' } )
	).toBeNull();
	await click( screen.getByRole( 'button', { name: 'Try again' } ) );
	await screen.findByRole( 'table' );
	expect( api.getLeads ).toHaveBeenCalledTimes( 2 );
} );

test( 'a failure that cannot be fixed by waiting has neither link nor retry', async () => {
	setup( [
		fail(
			restError(
				'whatcleads_request_rejected',
				'WhatConverts refused the request.',
				{ status: 502, retryable: false }
			)
		),
	] );
	await shown( 'WhatConverts refused the request.' );
	expect(
		screen.queryByRole( 'link', { name: 'Go to Settings' } )
	).toBeNull();
	expect( screen.queryByRole( 'button', { name: 'Try again' } ) ).toBeNull();
} );

test( 'a network failure with no message gets a plain one', async () => {
	setup( [ fail( new TypeError( '' ) ) ] );
	expect( await shown( 'The leads could not be loaded.' ) ).toBe( true );
} );

test( 'a refresh that fails keeps the table that was on screen', async () => {
	setup( [
		pageOf( [ lead( 1 ) ] ),
		fail(
			restError(
				'whatcleads_server_error',
				'WhatConverts had a problem. Try again later.',
				{ status: 502, retryable: true }
			)
		),
	] );
	await screen.findByRole( 'table' );
	await click( screen.getByRole( 'button', { name: 'Refresh' } ) );
	await shown( /WhatConverts had a problem/ );
	expect( screen.getByRole( 'table' ) ).toBeInTheDocument();
} );

test( 'when nothing is connected, Try again is never offered even if the server marked it retryable', async () => {
	setup( [
		fail(
			restError(
				'whatcleads_not_configured',
				'Add your WhatConverts API token and secret in the plugin settings.',
				{ status: 400, retryable: true }
			)
		),
	] );
	await shown( /Add your WhatConverts API token/ );
	expect(
		screen.getByRole( 'link', { name: 'Go to Settings' } )
	).toBeInTheDocument();
	expect( screen.queryByRole( 'button', { name: 'Try again' } ) ).toBeNull();
} );