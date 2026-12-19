import {
	render,
	screen,
	waitFor,
	within,
	fireEvent,
	act,
} from '@testing-library/react';
import SettingsScreen from '../../src/settings/SettingsScreen';

const EMPTY = {
	api_token: '',
	has_secret: false,
	masked_secret: '',
	is_demo_mode: false,
	demo_scenario: '',
};
const SAVED = {
	api_token: 'tok123',
	has_secret: true,
	masked_secret: '••••••••1234',
	is_demo_mode: false,
	demo_scenario: '',
};

function fakeApi( initial, overrides = {} ) {
	return {
		getSettings: jest.fn( () => Promise.resolve( initial ) ),
		saveSettings: jest.fn( () => Promise.resolve( SAVED ) ),
		disconnect: jest.fn( () => Promise.resolve( EMPTY ) ),
		testConnection: jest.fn( () =>
			Promise.resolve( {
				success: true,
				code: '',
				message: 'Connected.',
				is_demo_mode: false,
			} )
		),
		...overrides,
	};
}

// Notice also copies its text into a hidden screen-reader region, so text can appear twice.
const shown = async ( text ) =>
	( await screen.findAllByText( text ) ).length > 0;

async function open( api ) {
	render( <SettingsScreen api={ api } /> );
	await screen.findByLabelText( 'API token' );
	const user = {
		type: async ( el, text ) => {
			const submit = text.endsWith( '{Enter}' );
			const value = text.replace( '{Enter}', '' );
			await act( async () => {
				fireEvent.change( el, { target: { value: el.value + value } } );
			} );
			if ( submit ) {
				await act( async () => {
					fireEvent.submit( el.closest( 'form' ) );
				} );
			}
		},
		click: async ( el ) => {
			await act( async () => {
				fireEvent.click( el );
			} );
		},
	};
	return user;
}

test( 'first visit: empty form, save disabled, no Disconnect, test disabled', async () => {
	await open( fakeApi( EMPTY ) );
	expect( screen.getByLabelText( 'API token' ) ).toHaveValue( '' );
	expect(
		screen.getByRole( 'button', { name: 'Save changes' } )
	).toBeDisabled();
	expect(
		screen.getByRole( 'button', { name: 'Test connection' } )
	).toBeDisabled();
	expect( screen.queryByRole( 'button', { name: 'Disconnect' } ) ).toBeNull();
} );

test( 'saved: shows token, masks the secret as a placeholder only, never the real secret', async () => {
	await open( fakeApi( SAVED ) );
	expect( screen.getByLabelText( 'API token' ) ).toHaveValue( 'tok123' );
	const secret = screen.getByLabelText( 'API secret' );
	expect( secret ).toHaveValue( '' );
	expect( secret ).toHaveAttribute( 'placeholder', '••••••••1234' );
	expect( secret ).toHaveAttribute( 'type', 'password' );
	expect(
		screen.getByRole( 'button', { name: 'Test connection' } )
	).toBeEnabled();
	expect(
		screen.getByRole( 'button', { name: 'Save changes' } )
	).toBeDisabled();
} );

test( 'saving sends the token and secret, clears the secret field and confirms', async () => {
	const api = fakeApi( EMPTY );
	const user = await open( api );
	await user.type( screen.getByLabelText( 'API token' ), 'tok123' );
	await user.type(
		screen.getByLabelText( 'API secret' ),
		's3cr3t-value-1234'
	);
	await user.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	expect( await shown( 'Settings saved.' ) ).toBe( true );
	expect( api.saveSettings ).toHaveBeenCalledWith( {
		apiToken: 'tok123',
		apiSecret: 's3cr3t-value-1234',
	} );
	expect( screen.getByLabelText( 'API secret' ) ).toHaveValue( '' );
	expect( document.body.textContent ).not.toContain( 's3cr3t-value-1234' );
} );

test( 'Enter in a field submits the form', async () => {
	const api = fakeApi( EMPTY );
	const user = await open( api );
	await user.type( screen.getByLabelText( 'API token' ), 'tok123' );
	await user.type( screen.getByLabelText( 'API secret' ), 'abc{Enter}' );
	await waitFor( () =>
		expect( api.saveSettings ).toHaveBeenCalledTimes( 1 )
	);
} );

test( 'a server field error shows under that field and keeps what was typed', async () => {
	const api = fakeApi( EMPTY, {
		saveSettings: jest.fn( () =>
			Promise.reject( {
				code: 'whatcleads_secret_required',
				message: 'Enter the API secret.',
				data: { status: 400, field: 'api_secret' },
			} )
		),
	} );
	const user = await open( api );
	await user.type( screen.getByLabelText( 'API token' ), 'tok123' );
	await user.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	expect( await shown( 'Enter the API secret.' ) ).toBe( true );
	expect( screen.getByLabelText( 'API secret' ) ).toHaveAttribute(
		'aria-invalid',
		'true'
	);
	expect( screen.getByLabelText( 'API token' ) ).toHaveValue( 'tok123' );
} );

test( 'an error with no field is shown as a message', async () => {
	const api = fakeApi( EMPTY, {
		saveSettings: jest.fn( () =>
			Promise.reject( {
				code: 'whatcleads_save_failed',
				message: 'The settings could not be saved.',
				data: { status: 500, field: '' },
			} )
		),
	} );
	const user = await open( api );
	await user.type( screen.getByLabelText( 'API token' ), 'x' );
	await user.type( screen.getByLabelText( 'API secret' ), 'y' );
	await user.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	expect( await shown( 'The settings could not be saved.' ) ).toBe( true );
} );

test( 'a network failure is reported, not swallowed', async () => {
	const api = fakeApi( EMPTY, {
		saveSettings: jest.fn( () => Promise.reject( new TypeError( '' ) ) ),
	} );
	const user = await open( api );
	await user.type( screen.getByLabelText( 'API token' ), 'x' );
	await user.type( screen.getByLabelText( 'API secret' ), 'y' );
	await user.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	expect( await shown( 'The settings could not be saved.' ) ).toBe( true );
} );

test( 'editing the token disables Test and says to save first', async () => {
	const user = await open( fakeApi( SAVED ) );
	await user.type( screen.getByLabelText( 'API token' ), 'x' );
	expect(
		screen.getByRole( 'button', { name: 'Test connection' } )
	).toBeDisabled();
	expect(
		screen.getByText( /Save your changes before testing/ )
	).toBeInTheDocument();
} );

test( 'test connection success and failure', async () => {
	const api = fakeApi( SAVED );
	const user = await open( api );
	await user.click(
		screen.getByRole( 'button', { name: 'Test connection' } )
	);
	expect( await shown( 'Connected to WhatConverts.' ) ).toBe( true );

	api.testConnection.mockResolvedValueOnce( {
		success: false,
		code: 'whatcleads_auth_failed',
		message:
			'WhatConverts rejected the credentials. Check your API token and secret.',
		is_demo_mode: false,
	} );
	await user.click(
		screen.getByRole( 'button', { name: 'Test connection' } )
	);
	expect(
		await shown(
			/Connection failed: WhatConverts rejected the credentials/
		)
	).toBe( true );
} );

test( 'demo mode banner, plain and with a failure scenario', async () => {
	const { unmount } = render(
		<SettingsScreen
			api={ fakeApi( {
				...SAVED,
				api_token: 'whatcleads_demo',
				is_demo_mode: true,
			} ) }
		/>
	);
	expect(
		await shown( /Demo mode is on. Leads come from sample data/ )
	).toBe( true );
	unmount();
	render(
		<SettingsScreen
			api={ fakeApi( {
				...SAVED,
				api_token: 'whatcleads_demo_429',
				is_demo_mode: true,
				demo_scenario: '429',
			} ) }
		/>
	);
	expect( await shown( /every request will fail as "429"/ ) ).toBe( true );
} );

test( 'the flaky demo key says what it does, not that every request fails', async () => {
	render(
		<SettingsScreen
			api={ fakeApi( {
				...SAVED,
				api_token: 'whatcleads_demo_flaky',
				is_demo_mode: true,
				demo_scenario: 'flaky',
			} ) }
		/>
	);
	expect(
		await shown(
			/Sending a form submission fails twice with a temporary error and then works/
		)
	).toBe( true );
	expect( screen.queryByText( /every request will fail/ ) ).toBeNull();
} );

test( 'disconnect asks first, Cancel changes nothing', async () => {
	const api = fakeApi( SAVED );
	const user = await open( api );
	await user.click( screen.getByRole( 'button', { name: 'Disconnect' } ) );
	const dialog = await screen.findByRole( 'dialog' );
	expect(
		within( dialog ).getByText( /form submissions that have not been sent/ )
	).toBeInTheDocument();
	await user.click(
		within( dialog ).getByRole( 'button', { name: 'Cancel' } )
	);
	expect( api.disconnect ).not.toHaveBeenCalled();
	expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	expect( screen.getByLabelText( 'API token' ) ).toHaveValue( 'tok123' );
} );

test( 'disconnect confirmed removes everything and empties the form', async () => {
	const api = fakeApi( SAVED );
	const user = await open( api );
	await user.click( screen.getByRole( 'button', { name: 'Disconnect' } ) );
	await user.click(
		within( await screen.findByRole( 'dialog' ) ).getByRole( 'button', {
			name: 'Disconnect and remove data',
		} )
	);
	expect(
		await shown( /Disconnected\. Your credentials and all data/ )
	).toBe( true );
	expect( api.disconnect ).toHaveBeenCalledTimes( 1 );
	expect( screen.getByLabelText( 'API token' ) ).toHaveValue( '' );
	expect( screen.queryByRole( 'button', { name: 'Disconnect' } ) ).toBeNull();
} );

test( 'a load failure is shown', async () => {
	render(
		<SettingsScreen
			api={ fakeApi( EMPTY, {
				getSettings: jest.fn( () =>
					Promise.reject( {
						code: 'rest_forbidden',
						message:
							'Sorry, you are not allowed to manage these settings.',
					} )
				),
			} ) }
		/>
	);
	expect(
		await shown( 'Sorry, you are not allowed to manage these settings.' )
	).toBe( true );
} );