/* @jsxRuntime classic */
/* @jsx createElement */
/* @jsxFrag Fragment */
/**
 * The Leads screen: recent leads for a date range, a page at a time.
 *
 * What it shows comes from GET /leads (includes/Rest/LeadsController.php), which
 * caches each page. The Refresh button asks for a fresh copy.
 */
import {
	createElement,
	Fragment,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner, TextControl } from '@wordpress/components';
import { errorMessage } from '../api';
import { formatAge, formatLeadDate, presetRange } from './dates';

const PRESETS = [ 7, 30, 90 ];

/**
 * The current time, refreshed every 30 seconds so "3 minutes ago" stays right.
 *
 * @return {number} Milliseconds since the epoch.
 */
function useNow() {
	const [ now, setNow ] = useState( Date.now() );

	useEffect( () => {
		const timer = setInterval( () => setNow( Date.now() ), 30000 );

		return () => clearInterval( timer );
	}, [] );

	return now;
}

export default function LeadsScreen( { api, settingsUrl } ) {
	// The page of leads on screen, as the server returned it.
	const [ data, setData ] = useState( null );
	// What is typed in the two date boxes, which may not be applied yet.
	const [ draft, setDraft ] = useState( { start: '', end: '' } );
	// 'load' for the first load, a new range or a new page; 'refresh' for the Refresh button.
	const [ busy, setBusy ] = useState( 'load' );
	// A problem loading leads, shown in place of the table when nothing has loaded.
	const [ error, setError ] = useState( null );
	// A problem with a date box, shown under it.
	const [ fieldError, setFieldError ] = useState( null );

	// Only the newest request may change what is on screen.
	const latestRequest = useRef( 0 );
	const now = useNow();

	const load = useCallback(
		async ( { start, end, page = 1, refresh = false } ) => {
			const id = ++latestRequest.current;

			setBusy( refresh ? 'refresh' : 'load' );
			setError( null );
			setFieldError( null );

			try {
				let result = await api.getLeads( {
					startDate: start,
					endDate: end,
					page,
					refresh,
				} );

				// The range shrank (after a refresh, say) and this page no longer exists.
				if (
					id === latestRequest.current &&
					result.leads.length === 0 &&
					result.total_pages > 0 &&
					page > result.total_pages
				) {
					result = await api.getLeads( {
						startDate: start,
						endDate: end,
						page: result.total_pages,
					} );
				}

				if ( id !== latestRequest.current ) {
					return;
				}

				setData( result );
				setDraft( {
					start: result.range.start_date,
					end: result.range.end_date,
				} );
			} catch ( caught ) {
				if ( id !== latestRequest.current ) {
					return;
				}

				if ( 'whatcleads_invalid_leads_query' === caught?.code ) {
					setFieldError( {
						field: caught.data?.field,
						message: caught.message,
					} );
				} else {
					setError( {
						code: caught?.code || '',
						message: errorMessage(
							caught,
							__(
								'The leads could not be loaded.',
								'whatconvertsleads'
							)
						),
						retryable: !! caught?.data?.retryable,
					} );
				}
			} finally {
				if ( id === latestRequest.current ) {
					setBusy( '' );
				}
			}
		},
		[ api ]
	);

	// First visit: no dates, so the server picks the last 7 days.
	useEffect( () => {
		load( {} );
	}, [ load ] );

	const range = data
		? { start: data.range.start_date, end: data.range.end_date }
		: { start: '', end: '' };
	const isBusy = '' !== busy;

	const applyRange = ( start, end ) => {
		if ( ! start || ! end ) {
			setFieldError( {
				field: start ? 'end_date' : 'start_date',
				message: __(
					'Choose a start and an end date.',
					'whatconvertsleads'
				),
			} );
			return;
		}

		if ( end < start ) {
			setFieldError( {
				field: 'end_date',
				message: __(
					'The end date must not be before the start date.',
					'whatconvertsleads'
				),
			} );
			return;
		}

		load( { start, end } );
	};

	const goToPage = ( page ) =>
		load( { start: range.start, end: range.end, page } );

	const onRefresh = () =>
		load( {
			start: range.start,
			end: range.end,
			page: data?.page_number || 1,
			refresh: true,
		} );

	const needsSettings =
		error &&
		( 'whatcleads_not_configured' === error.code ||
			'whatcleads_auth_failed' === error.code );

	return (
		<div className="whatcleads-leads">
			<h1>{ __( 'WhatConverts Leads', 'whatconvertsleads' ) }</h1>

			<form
				className="whatcleads-toolbar"
				onSubmit={ ( event ) => {
					event.preventDefault();
					applyRange( draft.start, draft.end );
				} }
				noValidate
			>
				<TextControl
					__nextHasNoMarginBottom
					type="date"
					label={ __( 'From', 'whatconvertsleads' ) }
					value={ draft.start }
					onChange={ ( start ) => setDraft( { ...draft, start } ) }
					disabled={ isBusy }
					aria-invalid={ 'start_date' === fieldError?.field }
				/>
				<TextControl
					__nextHasNoMarginBottom
					type="date"
					label={ __( 'To', 'whatconvertsleads' ) }
					value={ draft.end }
					onChange={ ( end ) => setDraft( { ...draft, end } ) }
					disabled={ isBusy }
					aria-invalid={ 'end_date' === fieldError?.field }
				/>
				<Button variant="primary" type="submit" disabled={ isBusy }>
					{ __( 'Apply', 'whatconvertsleads' ) }
				</Button>

				<div className="whatcleads-presets">
					{ PRESETS.map( ( days ) => (
						<Button
							key={ days }
							variant="tertiary"
							disabled={ isBusy }
							onClick={ () => {
								const preset = presetRange( days );
								applyRange( preset.start, preset.end );
							} }
						>
							{ sprintf(
								/* translators: %d: number of days. */
								_n(
									'Last %d day',
									'Last %d days',
									days,
									'whatconvertsleads'
								),
								days
							) }
						</Button>
					) ) }
				</div>
			</form>

			<p className="description">
				{ __(
					'Dates are whole days in UTC, up to 400 days at a time. Times in the table are shown in your own time zone.',
					'whatconvertsleads'
				) }
			</p>

			{ fieldError && (
				<Notice status="error" isDismissible={ false }>
					{ fieldError.message }
				</Notice>
			) }

			{ error && (
				<Notice status="error" isDismissible={ false }>
					<p>{ error.message }</p>
					<p className="whatcleads-notice-actions">
						{ needsSettings && settingsUrl && (
							<Button variant="link" href={ settingsUrl }>
								{ __( 'Go to Settings', 'whatconvertsleads' ) }
							</Button>
						) }
						{ ! needsSettings && error.retryable && (
							<Button
								variant="link"
								onClick={ () =>
									load( {
										start: range.start,
										end: range.end,
									} )
								}
							>
								{ __( 'Try again', 'whatconvertsleads' ) }
							</Button>
						) }
					</p>
				</Notice>
			) }

			{ ! data && isBusy && <Spinner /> }

			{ data && (
				<>
					<div className="whatcleads-summary">
						<span>
							{ sprintf(
								/* translators: %d: number of leads. */
								_n(
									'%d lead',
									'%d leads',
									data.total_leads,
									'whatconvertsleads'
								),
								data.total_leads
							) }
						</span>
						<span className="whatcleads-updated">
							{ sprintf(
								/* translators: %s: how long ago, such as "3 minutes ago". */
								__( 'Updated %s', 'whatconvertsleads' ),
								formatAge( data.cache.fetched_at, now )
							) }
							{ data.cache.hit &&
								' · ' +
									__( 'saved results', 'whatconvertsleads' ) }
						</span>
						<Button
							variant="secondary"
							onClick={ onRefresh }
							isBusy={ 'refresh' === busy }
							disabled={ isBusy }
						>
							{ __( 'Refresh', 'whatconvertsleads' ) }
						</Button>
					</div>

					<div aria-busy={ isBusy }>
						{ data.leads.length > 0 ? (
							<table className="wp-list-table widefat fixed striped">
								<caption className="screen-reader-text">
									{ __( 'Leads', 'whatconvertsleads' ) }
								</caption>
								<thead>
									<tr>
										<th scope="col">
											{ __(
												'Date created',
												'whatconvertsleads'
											) }
										</th>
										<th scope="col">
											{ __(
												'Lead type',
												'whatconvertsleads'
											) }
										</th>
										<th scope="col">
											{ __(
												'Source',
												'whatconvertsleads'
											) }
										</th>
										<th scope="col">
											{ __(
												'Status',
												'whatconvertsleads'
											) }
										</th>
									</tr>
								</thead>
								<tbody>
									{ data.leads.map( ( lead ) => (
										<tr key={ lead.lead_id }>
											<td title={ lead.date_created }>
												{ formatLeadDate(
													lead.date_created
												) }
											</td>
											<td>{ lead.lead_type }</td>
											<td>{ lead.lead_source }</td>
											<td>{ lead.lead_status }</td>
										</tr>
									) ) }
								</tbody>
							</table>
						) : (
							<p className="whatcleads-empty">
								{ __(
									'No leads in this date range.',
									'whatconvertsleads'
								) }
							</p>
						) }
					</div>

					{ data.total_pages > 1 && (
						<div className="whatcleads-pagination">
							<Button
								variant="secondary"
								onClick={ () =>
									goToPage( data.page_number - 1 )
								}
								disabled={ isBusy || data.page_number <= 1 }
							>
								{ __( 'Previous', 'whatconvertsleads' ) }
							</Button>
							<span>
								{ sprintf(
									/* translators: 1: current page number, 2: total number of pages. */
									__(
										'Page %1$d of %2$d',
										'whatconvertsleads'
									),
									data.page_number,
									data.total_pages
								) }
							</span>
							<Button
								variant="secondary"
								onClick={ () =>
									goToPage( data.page_number + 1 )
								}
								disabled={
									isBusy ||
									data.page_number >= data.total_pages
								}
							>
								{ __( 'Next', 'whatconvertsleads' ) }
							</Button>
						</div>
					) }
				</>
			) }
		</div>
	);
}
