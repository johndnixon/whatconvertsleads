/**
 * Tests for the "temporarily or permanently?" prompt (assets/deactivate.js).
 *
 * Runs against a Plugins screen row made like WordPress makes it. The test
 * browser has no real <dialog> behaviour, so open and close are stood in for.
 */
const path = require( 'path' );

const SCRIPT = path.resolve( __dirname, '../../assets/deactivate.js' );
const BASENAME = 'whatconvertsleads/whatconvertsleads.php';
const REMOVE_URL =
	'https://example.test/wp-admin/admin-post.php?action=whatcleads_remove&_wpnonce=abc123';
const DEACTIVATE_HREF =
	'plugins.php?action=deactivate&plugin=whatconvertsleads%2Fwhatconvertsleads.php&_wpnonce=def456';

const STRINGS = {
	title: 'Deactivate WhatConverts Lead Connector?',
	keepLabel: 'Deactivate temporarily',
	keepText: 'Your settings are kept.',
	removeLabel: 'Remove permanently',
	removeText: 'Everything it stored is deleted.',
	cancelLabel: 'Cancel',
};

const PLUGINS_SCREEN = `
<table><tbody id="the-list">
	<tr class="active" data-slug="whatconvertsleads" data-plugin="${ BASENAME }">
		<td><strong>WhatConverts Lead Connector</strong>
			<div class="row-actions visible">
				<span class="settings"><a href="options-general.php?page=whatconvertsleads-settings">Settings</a> | </span>
				<span class="deactivate"><a id="deactivate-mine" href="${ DEACTIVATE_HREF }">Deactivate</a></span>
			</div>
		</td>
	</tr>
	<tr class="active" data-slug="other" data-plugin="other/other.php">
		<td><strong>Other plugin</strong>
			<div class="row-actions visible">
				<span class="deactivate"><a id="deactivate-other" href="plugins.php?action=deactivate&amp;plugin=other%2Fother.php&amp;_wpnonce=zzz">Deactivate</a></span>
			</div>
		</td>
	</tr>
</tbody></table>`;

// Every document-level listener the script adds is removed after each test,
// so one test's copy of the script does not answer in the next test.
const added = [];
const realAdd = document.addEventListener.bind( document );

let showModal;

const load = ( config ) => {
	window.whatcleadsDeactivate = config;
	jest.isolateModules( () => {
		require( SCRIPT );
	} );
};

const standardConfig = () => ( {
	basename: BASENAME,
	removeUrl: REMOVE_URL,
	strings: { ...STRINGS },
} );

/**
 * Clicks an element and reports whether the script took the click over.
 * The test also cancels the click afterwards, so the test browser does not
 * try to open the link.
 *
 * @param {Element} el   What to click.
 * @param {Object}  init Extra details of the click (keys held, which button).
 * @return {boolean|null} Whether the script had already cancelled the click.
 */
const click = ( el, init = {} ) => {
	let intercepted = null;
	const spy = ( event ) => {
		intercepted = event.defaultPrevented;
		event.preventDefault();
	};
	document.addEventListener( 'click', spy );
	el.dispatchEvent(
		new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
			button: 0,
			...init,
		} )
	);
	document.removeEventListener( 'click', spy );

	return intercepted;
};

const dialog = () => document.querySelector( 'dialog' );
const $ = ( selector, root = document ) => root.querySelector( selector );

beforeAll( () => {
	// jsdom has the element but not the behaviour.
	window.HTMLDialogElement.prototype.showModal = function () {
		showModal( this );
		this.setAttribute( 'open', '' );
	};
	window.HTMLDialogElement.prototype.close = function () {
		this.removeAttribute( 'open' );
		this.dispatchEvent( new window.Event( 'close' ) );
	};
} );

beforeEach( () => {
	showModal = jest.fn();
	document.body.innerHTML = PLUGINS_SCREEN;
	jest.spyOn( document, 'addEventListener' ).mockImplementation(
		( type, fn, options ) => {
			added.push( [ type, fn, options ] );
			realAdd( type, fn, options );
		}
	);
} );

afterEach( () => {
	added.splice( 0 ).forEach( ( [ type, fn, options ] ) => {
		document.removeEventListener( type, fn, options );
	} );
	jest.restoreAllMocks();
	delete window.whatcleadsDeactivate;
} );

describe( 'clicking Deactivate on this plugin', () => {
	it( 'opens the prompt instead of deactivating at once', () => {
		load( standardConfig() );

		const intercepted = click( $( '#deactivate-mine' ) );

		expect( intercepted ).toBe( true ); // The script took the click over.
		expect( showModal ).toHaveBeenCalledTimes( 1 );
		expect( dialog() ).toBeInTheDocument();
		expect( dialog() ).toHaveAttribute( 'open' );
	} );

	it( 'does not let the browser follow the link underneath', () => {
		load( standardConfig() );
		const link = $( '#deactivate-mine' );
		const event = new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
			button: 0,
		} );

		link.dispatchEvent( event );

		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'is named by its title', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		expect( dialog() ).toHaveAccessibleName(
			'Deactivate WhatConverts Lead Connector?'
		);
	} );

	it( 'offers two ways out: the row’s own Deactivate link, and the removal address', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		const links = Array.from( dialog().querySelectorAll( 'a' ) );

		expect( links.map( ( a ) => a.textContent ) ).toEqual( [
			'Deactivate temporarily',
			'Remove permanently',
		] );
		// The same address the row's link goes to, as the browser resolves it.
		expect( links[ 0 ].href ).toBe( $( '#deactivate-mine' ).href );
		expect( links[ 0 ].href ).toContain( DEACTIVATE_HREF );
		expect( links[ 1 ].getAttribute( 'href' ) ).toBe( REMOVE_URL );
	} );

	it( 'says what each choice does', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		expect( dialog() ).toHaveTextContent( 'Your settings are kept.' );
		expect( dialog() ).toHaveTextContent(
			'Everything it stored is deleted.'
		);
	} );

	it( 'puts the cursor on Cancel, so a stray Enter does not delete anything', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		expect( document.activeElement ).toBe( $( 'button', dialog() ) );
		expect( document.activeElement ).toHaveTextContent( 'Cancel' );
	} );

	it( 'shows the words as text, never as markup', () => {
		const config = standardConfig();
		config.strings.title = '<img src=x onerror=alert(1)>';
		config.strings.removeText = '<b>bold</b>';
		load( config );
		click( $( '#deactivate-mine' ) );

		expect( dialog().querySelector( 'img' ) ).toBeNull();
		expect( dialog().querySelector( 'b' ) ).toBeNull();
		expect( dialog() ).toHaveTextContent( '<img src=x onerror=alert(1)>' );
	} );
} );

describe( 'closing the prompt', () => {
	it( 'closes on Cancel, and leaves nothing behind', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		$( 'button', dialog() ).click();

		expect( dialog() ).toBeNull();
	} );

	it( 'closes when the dimmed area around the box is clicked', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );
		const box = dialog();

		box.dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true } )
		);

		expect( dialog() ).toBeNull();
	} );

	it( 'stays open when something inside the box is clicked', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );

		$( 'h2', dialog() ).dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true } )
		);

		expect( dialog() ).toBeInTheDocument();
	} );

	it( 'opens a fresh prompt the next time, not a second copy', () => {
		load( standardConfig() );
		click( $( '#deactivate-mine' ) );
		$( 'button', dialog() ).click();

		click( $( '#deactivate-mine' ) );

		expect( document.querySelectorAll( 'dialog' ) ).toHaveLength( 1 );
		expect( showModal ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'follows the link that was current when it opened', () => {
		load( standardConfig() );
		const link = $( '#deactivate-mine' );
		link.setAttribute(
			'href',
			'plugins.php?action=deactivate&_wpnonce=fresh'
		);

		click( link );

		expect( dialog().querySelector( 'a' ).href ).toContain(
			'plugins.php?action=deactivate&_wpnonce=fresh'
		);
	} );
} );

describe( 'clicks the prompt leaves alone', () => {
	it( 'another plugin’s Deactivate link', () => {
		load( standardConfig() );

		const intercepted = click( $( '#deactivate-other' ) );

		expect( intercepted ).toBe( false );
		expect( dialog() ).toBeNull();
		expect( showModal ).not.toHaveBeenCalled();
	} );

	it( 'other links in this plugin’s row', () => {
		load( standardConfig() );

		click( $( '.settings a' ) );

		expect( dialog() ).toBeNull();
	} );

	it.each( [
		[ 'ctrl', { ctrlKey: true } ],
		[ 'command', { metaKey: true } ],
		[ 'shift', { shiftKey: true } ],
		[ 'alt', { altKey: true } ],
		[ 'middle button', { button: 1 } ],
		[ 'right button', { button: 2 } ],
	] )( 'a %s-click (open in a new tab and the like)', ( name, init ) => {
		load( standardConfig() );

		click( $( '#deactivate-mine' ), init );

		expect( dialog() ).toBeNull();
	} );

	it( 'a click that something else already handled', () => {
		load( standardConfig() );
		const handled = ( event ) => event.preventDefault();
		document.addEventListener( 'click', handled, true );

		click( $( '#deactivate-mine' ) );

		expect( dialog() ).toBeNull();
	} );

	it( 'a click on something that is not an element', () => {
		load( standardConfig() );

		expect( () =>
			document.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true, button: 0 } )
			)
		).not.toThrow();
		expect( dialog() ).toBeNull();
	} );
} );

describe( 'when the prompt cannot work', () => {
	it( 'does nothing without its settings', () => {
		load( undefined );

		click( $( '#deactivate-mine' ) );

		expect( dialog() ).toBeNull();
	} );

	it.each( [ 'basename', 'removeUrl', 'strings' ] )(
		'does nothing when %s is missing, so the normal link works',
		( key ) => {
			const config = standardConfig();
			delete config[ key ];
			load( config );

			const intercepted = click( $( '#deactivate-mine' ) );

			expect( intercepted ).toBe( false );
			expect( dialog() ).toBeNull();
		}
	);

	it( 'does nothing when the browser has no dialog element at all', () => {
		const original = window.HTMLDialogElement;
		delete window.HTMLDialogElement;

		try {
			load( standardConfig() );
			const event = new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
				button: 0,
			} );
			$( '#deactivate-mine' ).dispatchEvent( event );

			expect( event.defaultPrevented ).toBe( false );
			expect( dialog() ).toBeNull();
		} finally {
			window.HTMLDialogElement = original;
		}
	} );

	it( 'does nothing when the browser cannot show a modal box', () => {
		load( standardConfig() );
		const original = window.HTMLDialogElement.prototype.showModal;
		delete window.HTMLDialogElement.prototype.showModal;

		try {
			const event = new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
				button: 0,
			} );
			$( '#deactivate-mine' ).dispatchEvent( event );

			expect( event.defaultPrevented ).toBe( false );
			expect( dialog() ).toBeNull();
		} finally {
			window.HTMLDialogElement.prototype.showModal = original;
		}
	} );
} );