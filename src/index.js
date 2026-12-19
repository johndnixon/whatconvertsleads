/* @jsxRuntime classic */
/* @jsx createElement */
/* @jsxFrag Fragment */
/**
 * Entry point. Mounts the screen named by the container that includes/Admin/Page.php
 * prints: <div id="whatcleads-app" data-view="settings|leads" data-rest-namespace="...">.
 */
import { createElement, createRoot } from '@wordpress/element';
import { createApi } from './api';
import LeadsScreen from './leads/LeadsScreen';
import SettingsScreen from './settings/SettingsScreen';
import './style.scss';

const container = document.getElementById( 'whatcleads-app' );

if ( container ) {
	const { view, restNamespace, settingsUrl } = container.dataset;
	const api = createApi( restNamespace );

	if ( 'settings' === view ) {
		createRoot( container ).render( <SettingsScreen api={ api } /> );
	} else if ( 'leads' === view ) {
		createRoot( container ).render(
			<LeadsScreen api={ api } settingsUrl={ settingsUrl } />
		);
	}
}
