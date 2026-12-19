/* @jsxRuntime classic */
/* @jsx createElement */
/* @jsxFrag Fragment */
/**
 * What the block looks like in the editor.
 *
 * The form itself is made by the server when the page is viewed, so the editor
 * shows a simple stand-in and the two settings in the sidebar.
 */
import { createElement, Fragment } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
// The block editor's packages are supplied by WordPress itself when the editor
// loads (the build lists them as dependencies), so they are not installed here.
// eslint-disable-next-line import/no-unresolved
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, Placeholder, TextControl } from '@wordpress/components';

// The same limits the server applies (it cuts anything longer).
const MAX_FORM_NAME = 100;
const MAX_BUTTON_TEXT = 40;

export default function Edit( { attributes, setAttributes } ) {
	const { formName, buttonText } = attributes;

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Form settings', 'whatconvertsleads' ) }>
					<TextControl
						label={ __( 'Form name', 'whatconvertsleads' ) }
						help={ __(
							'Shown in WhatConverts, so leads from different pages can be told apart. Leave empty to use the default name.',
							'whatconvertsleads'
						) }
						value={ formName }
						maxLength={ MAX_FORM_NAME }
						onChange={ ( value ) =>
							setAttributes( { formName: value } )
						}
					/>
					<TextControl
						label={ __( 'Button text', 'whatconvertsleads' ) }
						help={ __(
							'Leave empty to use the default label.',
							'whatconvertsleads'
						) }
						value={ buttonText }
						maxLength={ MAX_BUTTON_TEXT }
						onChange={ ( value ) =>
							setAttributes( { buttonText: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<Placeholder
					icon="email"
					label={ __( 'WhatConverts Form', 'whatconvertsleads' ) }
					instructions={ __(
						'A contact form with name, email, phone and message. Each submission is sent to WhatConverts as a lead. Visitors see the form once WhatConverts is connected under Settings → WhatConverts.',
						'whatconvertsleads'
					) }
				>
					{ formName && (
						<p>
							{ sprintf(
								/* translators: %s: the name given to the form. */
								__( 'Form name: %s', 'whatconvertsleads' ),
								formName
							) }
						</p>
					) }
				</Placeholder>
			</div>
		</>
	);
}
