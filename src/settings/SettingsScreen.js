/* @jsxRuntime classic */
/* @jsx createElement */
/* @jsxFrag Fragment */
/**
 * The Settings screen: API token and secret, with Save, Test connection and
 * Disconnect.
 *
 * The browser never holds the real secret. The server sends only a masked form
 * ("••••••••1234"), and a blank secret field on save means "keep the saved one".
 */
import { createElement, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { errorMessage } from '../api';

const EMPTY_VIEW = {
	api_token: '',
	has_secret: false,
	masked_secret: '',
	is_demo_mode: false,
	demo_scenario: '',
};

/**
 * What the demo-mode notice says. The "flaky" key fails only a couple of
 * times, so it must not say that every request fails.
 *
 * @param {string} scenario The saved demo scenario, or an empty string.
 * @return {string} The message.
 */
function demoMessage( scenario ) {
	if ( 'flaky' === scenario ) {
		return __(
			'Demo mode is on. Leads come from sample data and no request is sent to WhatConverts. Sending a form submission fails twice with a temporary error and then works, so you can watch the retry queue.',
			'whatconvertsleads'
		);
	}

	if ( scenario ) {
		return sprintf(
			/* translators: %s: the simulated failure, such as 429. */
			__(
				'Demo mode is on. No request is sent to WhatConverts, and every request will fail as "%s" to show how errors look.',
				'whatconvertsleads'
			),
			scenario
		);
	}

	return __(
		'Demo mode is on. Leads come from sample data and no request is sent to WhatConverts.',
		'whatconvertsleads'
	);
}

export default function SettingsScreen( { api } ) {
	// What the server says is saved.
	const [ saved, setSaved ] = useState( EMPTY_VIEW );
	// What is in the form right now.
	const [ token, setToken ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );

	const [ loading, setLoading ] = useState( true );
	// Which action is running: 'save', 'test', 'disconnect' or ''.
	const [ busy, setBusy ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ confirming, setConfirming ] = useState( false );

	useEffect( () => {
		let cancelled = false;

		api.getSettings()
			.then( ( view ) => {
				if ( cancelled ) {
					return;
				}
				setSaved( view );
				setToken( view.api_token );
			} )
			.catch( ( error ) => {
				if ( ! cancelled ) {
					setNotice( {
						status: 'error',
						text: errorMessage(
							error,
							__(
								'The settings could not be loaded.',
								'whatconvertsleads'
							)
						),
					} );
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoading( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ api ] );

	const isDirty = token !== saved.api_token || secret !== '';
	const isBusy = '' !== busy;
	const canTest = saved.api_token !== '' && saved.has_secret && ! isDirty;

	/**
	 * Resets the messages, runs an action and keeps the busy flag accurate.
	 *
	 * @param {string}   name   Which action, for the busy flag.
	 * @param {Function} action Async function doing the work.
	 */
	const run = async ( name, action ) => {
		setBusy( name );
		setNotice( null );
		setFieldErrors( {} );

		try {
			await action();
		} finally {
			setBusy( '' );
		}
	};

	const onSave = ( event ) => {
		event.preventDefault();

		if ( isBusy || ! isDirty ) {
			return;
		}

		run( 'save', async () => {
			try {
				const view = await api.saveSettings( {
					apiToken: token,
					apiSecret: secret,
				} );

				setSaved( view );
				setToken( view.api_token );
				// The secret now lives on the server only.
				setSecret( '' );
				setNotice( {
					status: 'success',
					text: __( 'Settings saved.', 'whatconvertsleads' ),
				} );
			} catch ( error ) {
				const message = errorMessage(
					error,
					__(
						'The settings could not be saved.',
						'whatconvertsleads'
					)
				);
				const field = error?.data?.field;

				if ( 'api_token' === field || 'api_secret' === field ) {
					setFieldErrors( { [ field ]: message } );
				} else {
					setNotice( { status: 'error', text: message } );
				}
			}
		} );
	};

	const onTest = () =>
		run( 'test', async () => {
			try {
				const result = await api.testConnection();

				if ( result.success ) {
					setNotice( {
						status: 'success',
						text: result.is_demo_mode
							? __(
									'Connected. This is demo mode, so no request was sent to WhatConverts.',
									'whatconvertsleads'
								)
							: __(
									'Connected to WhatConverts.',
									'whatconvertsleads'
								),
					} );
					return;
				}

				setNotice( {
					status: 'error',
					text: sprintf(
						/* translators: %s: the reason the connection failed. */
						__( 'Connection failed: %s', 'whatconvertsleads' ),
						result.message
					),
				} );
			} catch ( error ) {
				setNotice( {
					status: 'error',
					text: errorMessage(
						error,
						__(
							'The connection could not be tested.',
							'whatconvertsleads'
						)
					),
				} );
			}
		} );

	const onDisconnect = () => {
		setConfirming( false );

		run( 'disconnect', async () => {
			try {
				const view = await api.disconnect();

				setSaved( view );
				setToken( view.api_token );
				setSecret( '' );
				setNotice( {
					status: 'success',
					text: __(
						'Disconnected. Your credentials and all data stored by this plugin were removed.',
						'whatconvertsleads'
					),
				} );
			} catch ( error ) {
				setNotice( {
					status: 'error',
					text: errorMessage(
						error,
						__( 'Disconnecting failed.', 'whatconvertsleads' )
					),
				} );
			}
		} );
	};

	if ( loading ) {
		return (
			<div className="whatcleads-settings">
				<Spinner />
			</div>
		);
	}

	const hasAnythingSaved = saved.api_token !== '' || saved.has_secret;

	return (
		<div className="whatcleads-settings">
			<h1>
				{ __( 'WhatConverts Lead Connector', 'whatconvertsleads' ) }
			</h1>

			{ saved.is_demo_mode && (
				<Notice status="info" isDismissible={ false }>
					{ demoMessage( saved.demo_scenario ) }
				</Notice>
			) }

			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.text }
				</Notice>
			) }

			<Card>
				<CardBody>
					<form onSubmit={ onSave } noValidate>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'API token', 'whatconvertsleads' ) }
							value={ token }
							onChange={ setToken }
							disabled={ isBusy }
							autoComplete="off"
							spellCheck={ false }
							aria-invalid={ !! fieldErrors.api_token }
							help={
								fieldErrors.api_token ||
								__(
									'From the API key of your WhatConverts profile. To try the plugin with sample data, use whatcleads_demo.',
									'whatconvertsleads'
								)
							}
							className={
								fieldErrors.api_token
									? 'whatcleads-has-error'
									: ''
							}
						/>

						<div className="whatcleads-field">
							<TextControl
								__nextHasNoMarginBottom
								type="password"
								label={ __(
									'API secret',
									'whatconvertsleads'
								) }
								value={ secret }
								onChange={ setSecret }
								disabled={ isBusy }
								autoComplete="new-password"
								spellCheck={ false }
								placeholder={ saved.masked_secret }
								aria-invalid={ !! fieldErrors.api_secret }
								help={
									fieldErrors.api_secret ||
									( saved.has_secret
										? __(
												'A secret is saved. Leave this blank to keep it, or type a new one to replace it.',
												'whatconvertsleads'
											)
										: __(
												'It is stored on your site and never shown again in full.',
												'whatconvertsleads'
											) )
								}
								className={
									fieldErrors.api_secret
										? 'whatcleads-has-error'
										: ''
								}
							/>
						</div>

						<div className="whatcleads-actions">
							<Button
								variant="primary"
								type="submit"
								isBusy={ 'save' === busy }
								disabled={ isBusy || ! isDirty }
							>
								{ __( 'Save changes', 'whatconvertsleads' ) }
							</Button>

							<Button
								variant="secondary"
								onClick={ onTest }
								isBusy={ 'test' === busy }
								disabled={ isBusy || ! canTest }
							>
								{ __( 'Test connection', 'whatconvertsleads' ) }
							</Button>

							{ hasAnythingSaved && (
								<Button
									variant="tertiary"
									isDestructive
									onClick={ () => setConfirming( true ) }
									disabled={ isBusy }
									className="whatcleads-disconnect"
								>
									{ __( 'Disconnect', 'whatconvertsleads' ) }
								</Button>
							) }
						</div>

						{ isDirty && saved.has_secret && (
							<p className="description">
								{ __(
									'Save your changes before testing the connection. The test uses the saved credentials.',
									'whatconvertsleads'
								) }
							</p>
						) }
					</form>
				</CardBody>
			</Card>

			{ confirming && (
				<Modal
					title={ __(
						'Disconnect from WhatConverts?',
						'whatconvertsleads'
					) }
					onRequestClose={ () => setConfirming( false ) }
					size="medium"
				>
					<p>
						{ __(
							'This removes your saved API token and secret and all other data this plugin stores, including any form submissions that have not been sent yet. It cannot be undone.',
							'whatconvertsleads'
						) }
					</p>
					<div className="whatcleads-actions">
						<Button
							variant="secondary"
							onClick={ () => setConfirming( false ) }
						>
							{ __( 'Cancel', 'whatconvertsleads' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							onClick={ onDisconnect }
						>
							{ __(
								'Disconnect and remove data',
								'whatconvertsleads'
							) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}
