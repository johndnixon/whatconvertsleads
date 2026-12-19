/**
 * The REST routes the screens talk to (see includes/Rest/SettingsController.php).
 *
 * wp.apiFetch adds the REST root URL and the nonce, so the paths are relative.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * @param {string} namespace REST namespace, for example "whatconvertsleads/v1".
 * @return {Object} One function per route.
 */
export function createApi( namespace ) {
	const base = `/${ namespace }`;

	return {
		getSettings: () => apiFetch( { path: `${ base }/settings` } ),

		// A blank api_secret keeps the saved one.
		saveSettings: ( { apiToken, apiSecret } ) =>
			apiFetch( {
				path: `${ base }/settings`,
				method: 'POST',
				data: { api_token: apiToken, api_secret: apiSecret },
			} ),

		// One page of leads. Empty dates mean the server's default (the last 7 days).
		getLeads: ( { startDate, endDate, page = 1, refresh = false } ) => {
			const query = new URLSearchParams();

			if ( startDate ) {
				query.set( 'start_date', startDate );
			}
			if ( endDate ) {
				query.set( 'end_date', endDate );
			}
			query.set( 'page_number', String( page ) );
			if ( refresh ) {
				query.set( 'refresh', 'true' );
			}

			return apiFetch( {
				path: `${ base }/leads?${ query.toString() }`,
			} );
		},

		// Removes the credentials and every other piece of data the plugin stores.
		disconnect: () =>
			apiFetch( { path: `${ base }/settings`, method: 'DELETE' } ),

		// Tries the credentials that are already saved. It takes no input.
		testConnection: () =>
			apiFetch( { path: `${ base }/connection-test`, method: 'POST' } ),
	};
}

/**
 * A readable message from whatever apiFetch rejected with: a REST error
 * ({ code, message, data }), a network failure, or something unexpected.
 *
 * @param {*}      error    The rejection.
 * @param {string} fallback Text to use when there is nothing better.
 * @return {string} The message.
 */
export function errorMessage( error, fallback ) {
	return error && typeof error.message === 'string' && error.message
		? error.message
		: fallback;
}
