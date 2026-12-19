/**
 * Tests for the "WhatConverts Form" block's editor side.
 *
 * The editor packages (block-editor, blocks) only exist inside WordPress, so
 * they are replaced with small stand-ins here. What is tested is this plugin's
 * own part: what the block shows, what the two settings do, and what gets
 * registered.
 */
import { fireEvent, render, screen, within } from '@testing-library/react';

jest.mock(
	'@wordpress/block-editor',
	() => ( {
		useBlockProps: () => ( {
			className: 'wp-block-whatconvertsleads-form',
		} ),
		InspectorControls: ( { children } ) => (
			<div data-testid="sidebar">{ children }</div>
		),
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ), {
	virtual: true,
} );

// The editor's Placeholder watches its own size, which the test browser lacks.
global.ResizeObserver = class {
	observe() {}
	unobserve() {}
	disconnect() {}
};

const metadata = require( '../../src/form-block/block.json' );
const Edit = require( '../../src/form-block/Edit' ).default;

function setup( attributes = {} ) {
	const setAttributes = jest.fn();
	const view = render(
		<Edit
			attributes={ { formName: '', buttonText: '', ...attributes } }
			setAttributes={ setAttributes }
		/>
	);

	return { setAttributes, ...view };
}

describe( 'the block in the editor', () => {
	it( 'shows a stand-in that says what the block is and when visitors see it', () => {
		const { container } = setup();

		// Read inside the block only: the editor also announces the text to screen readers.
		const block = within( container );

		expect( block.getByText( 'WhatConverts Form' ) ).toBeInTheDocument();
		expect(
			block.getByText(
				/Visitors see the form once WhatConverts is connected/
			)
		).toBeInTheDocument();
		expect(
			container.querySelector( '.wp-block-whatconvertsleads-form' )
		).toBeInTheDocument();
	} );

	it( 'puts the two settings in the sidebar', () => {
		setup( { formName: 'Contact page', buttonText: 'Get in touch' } );
		const sidebar = screen.getByTestId( 'sidebar' );

		expect( sidebar ).toContainElement(
			screen.getByLabelText( 'Form name' )
		);
		expect( screen.getByLabelText( 'Form name' ) ).toHaveValue(
			'Contact page'
		);
		expect( sidebar ).toContainElement(
			screen.getByLabelText( 'Button text' )
		);
		expect( screen.getByLabelText( 'Button text' ) ).toHaveValue(
			'Get in touch'
		);
	} );

	it( 'saves the form name as formName, and only that', () => {
		const { setAttributes } = setup();

		fireEvent.change( screen.getByLabelText( 'Form name' ), {
			target: { value: 'Pricing page' },
		} );

		expect( setAttributes ).toHaveBeenCalledTimes( 1 );
		expect( setAttributes ).toHaveBeenCalledWith( {
			formName: 'Pricing page',
		} );
	} );

	it( 'saves the button text as buttonText, and only that', () => {
		const { setAttributes } = setup();

		fireEvent.change( screen.getByLabelText( 'Button text' ), {
			target: { value: 'Talk to us' },
		} );

		expect( setAttributes ).toHaveBeenCalledTimes( 1 );
		expect( setAttributes ).toHaveBeenCalledWith( {
			buttonText: 'Talk to us',
		} );
	} );

	it( 'stops typing at the lengths the server accepts', () => {
		setup();

		expect( screen.getByLabelText( 'Form name' ) ).toHaveAttribute(
			'maxlength',
			'100'
		);
		expect( screen.getByLabelText( 'Button text' ) ).toHaveAttribute(
			'maxlength',
			'40'
		);
	} );

	it( 'shows the form name in the stand-in only once there is one', () => {
		const { rerender, setAttributes } = setup();
		expect( screen.queryByText( /^Form name:/ ) ).not.toBeInTheDocument();

		rerender(
			<Edit
				attributes={ { formName: 'Contact page', buttonText: '' } }
				setAttributes={ setAttributes }
			/>
		);

		expect(
			screen.getByText( 'Form name: Contact page' )
		).toBeInTheDocument();
	} );

	it( 'shows a form name as plain text, never as markup', () => {
		const { container } = setup( {
			formName: '<img src=x onerror=alert(1)>',
		} );

		expect( container.querySelector( 'img' ) ).toBeNull();
		expect(
			screen.getByText( 'Form name: <img src=x onerror=alert(1)>' )
		).toBeInTheDocument();
	} );
} );

describe( 'registering the block', () => {
	function register() {
		let registered;
		let editScreen;
		jest.isolateModules( () => {
			const { registerBlockType } = require( '@wordpress/blocks' );
			registerBlockType.mockClear();
			require( '../../src/form-block/index' );
			registered = registerBlockType.mock.calls;
			// The copy of the screen that this load of index.js used.
			editScreen = require( '../../src/form-block/Edit' ).default;
		} );

		return { calls: registered, editScreen };
	}

	it( 'registers one block, under the name block.json gives it', () => {
		const { calls } = register();

		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ][ 0 ] ).toBe( 'whatconvertsleads/form' );
		expect( metadata.name ).toBe( 'whatconvertsleads/form' );
	} );

	it( 'uses the editor screen above and saves nothing in the post', () => {
		const { calls, editScreen } = register();
		const [ , settings ] = calls[ 0 ];

		expect( settings.edit ).toBe( editScreen );
		expect( settings.save() ).toBeNull();
	} );
} );

describe( 'block.json', () => {
	it( 'describes two text settings, empty by default', () => {
		expect( metadata.attributes ).toEqual( {
			formName: { type: 'string', default: '' },
			buttonText: { type: 'string', default: '' },
		} );
	} );

	it( 'is made for the editor version WordPress 6.4 has, with this plugin’s text domain', () => {
		expect( metadata.apiVersion ).toBe( 3 );
		expect( metadata.textdomain ).toBe( 'whatconvertsleads' );
		expect( metadata.editorScript ).toBe( 'file:./index.js' );
	} );

	it( 'has no front-end script or style, since the form loads its own', () => {
		for ( const key of [ 'script', 'viewScript', 'style', 'viewStyle' ] ) {
			expect( metadata ).not.toHaveProperty( key );
		}
	} );
} );