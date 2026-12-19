/**
 * Tests for the front-end form script (assets/form.js).
 *
 * Runs against tests/js/fixtures/form.html, which a PHP test keeps identical
 * to what FormRenderer really makes. fetch and the phone library are faked.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const MARKUP = fs.readFileSync(
	path.resolve( __dirname, 'fixtures/form.html' ),
	'utf8'
);
const SCRIPT = path.resolve( __dirname, '../../assets/form.js' );
const ENDPOINT =
	'https://example.test/wp-json/whatconvertsleads/v1/submissions';
const ASSETS = 'https://example.test/wp-content/plugins/whatconvertsleads/assets/';

/** Lets promises that are already settled run their callbacks. */
const flush = async () => {
	for ( let i = 0; i < 12; i++ ) {
		await Promise.resolve();
	}
};

/** A fetch response like the real one. */
const reply = ( status, body ) => ( {
	ok: status >= 200 && status < 300,
	status,
	json: () =>
		undefined === body
			? Promise.reject( new Error( 'not json' ) )
			: Promise.resolve( body ),
} );

let fetchMock;

/** Loads the script fresh, as the browser would after the page is ready. */
const loadScript = () => {
	jest.isolateModules( () => {
		require( SCRIPT );
	} );
};

const $ = ( selector, root = document ) => root.querySelector( selector );

const fill = ( values = {} ) => {
	const all = {
		name: 'Ada Lovelace',
		email: 'ada@example.com',
		phone: '+44 20 7946 0958',
		message: 'Hello there',
		...values,
	};
	Object.entries( all ).forEach( ( [ name, value ] ) => {
		const el = $( `[name="${ name }"]` );
		if ( el ) {
			el.value = value;
		}
	} );
};

const submit = async () => {
	$( 'form' ).dispatchEvent(
		new window.Event( 'submit', { bubbles: true, cancelable: true } )
	);
	await flush();
};

const sentBody = ( call = 0 ) => JSON.parse( fetchMock.mock.calls[ call ][ 1 ].body );

/** Elements the script added to <head>, so a test can "finish loading" them. */
let added;

beforeEach( () => {
	document.head.innerHTML = '';
	document.body.innerHTML = MARKUP;
	window.history.pushState( {}, '', '/contact/' );
	delete window.intlTelInput;
	fetchMock = jest.fn();
	window.fetch = fetchMock;
	added = [];
	jest.spyOn( document.head, 'appendChild' ).mockImplementation( ( el ) => {
		added.push( el );
		return el;
	} );
} );

afterEach( () => {
	jest.restoreAllMocks();
	jest.useRealTimers();
} );

describe( 'starting up', () => {
	it( 'leaves a form alone when its settings are missing or broken', async () => {
		$( '.whatcleads-form-wrap' ).setAttribute( 'data-whatcleads-config', '{nope' );
		loadScript();
		fill();

		await submit();

		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'leaves a form alone when the settings have no endpoint', async () => {
		$( '.whatcleads-form-wrap' ).setAttribute( 'data-whatcleads-config', '{"strings":{}}' );
		loadScript();

		await submit();

		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'does nothing on a page without a form', () => {
		document.body.innerHTML = '<p>Hello</p>';

		expect( () => loadScript() ).not.toThrow();
	} );

	it( 'starts the same form only once, even if the script runs twice', async () => {
		fetchMock.mockResolvedValue( reply( 200, { success: true, message: 'Thanks' } ) );
		loadScript();
		loadScript();
		fill();

		await submit();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for the page when it is still loading', async () => {
		fetchMock.mockResolvedValue( reply( 200, { success: true, message: 'Thanks' } ) );
		jest.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'loading' );
		loadScript();
		fill();

		await submit();
		expect( fetchMock ).not.toHaveBeenCalled();

		document.dispatchEvent( new window.Event( 'DOMContentLoaded' ) );
		await submit();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'works with several forms on one page', async () => {
		document.body.innerHTML = MARKUP + MARKUP.replace( /whatcleads-form-1/g, 'whatcleads-form-2' );
		fetchMock.mockResolvedValue( reply( 200, { success: true, message: 'Thanks' } ) );
		loadScript();

		const forms = document.querySelectorAll( 'form' );
		forms[ 1 ].querySelector( '[name="name"]' ).value = 'Second';
		forms[ 1 ].querySelector( '[name="email"]' ).value = 'two@example.com';
		forms[ 1 ].dispatchEvent( new window.Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flush();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( sentBody().name ).toBe( 'Second' );
		expect( forms[ 1 ].hidden ).toBe( true );
		expect( forms[ 0 ].hidden ).toBe( false );
	} );
} );

describe( 'sending', () => {
	beforeEach( () => {
		fetchMock.mockResolvedValue(
			reply( 200, { success: true, message: 'Thank you. We have received your message.' } )
		);
		loadScript();
	} );

	it( 'posts the form as JSON to the route', async () => {
		fill();

		await submit();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = fetchMock.mock.calls[ 0 ];
		expect( url ).toBe( ENDPOINT );
		expect( options.method ).toBe( 'POST' );
		expect( options.headers ).toEqual( { 'Content-Type': 'application/json' } );
		expect( sentBody() ).toEqual( {
			name: 'Ada Lovelace',
			email: 'ada@example.com',
			phone: '+44 20 7946 0958',
			message: 'Hello there',
			form_name: 'Contact page',
			whatcleads_website: '',
			page_url: 'http://localhost/contact/',
		} );
	} );

	it( 'sends the honeypot as it is, so the server can catch bots', async () => {
		fill();
		$( '[name="whatcleads_website"]' ).value = 'http://spam.example';

		await submit();

		expect( sentBody().whatcleads_website ).toBe( 'http://spam.example' );
	} );

	it( 'leaves the query string and fragment out of the page address', async () => {
		window.history.pushState( {}, '', '/contact/?email=ada@example.com&utm=1#top' );
		fill();

		await submit();

		expect( sentBody().page_url ).toBe( 'http://localhost/contact/' );
	} );

	it( 'shows the thank-you message in place of the form and moves focus to it', async () => {
		fill();

		await submit();

		const box = $( '.whatcleads-success' );
		expect( box.textContent ).toBe( 'Thank you. We have received your message.' );
		expect( box.getAttribute( 'role' ) ).toBe( 'status' );
		expect( document.activeElement ).toBe( box );
		expect( $( 'form' ).hidden ).toBe( true );
	} );

	it( 'shows the message as text, never as markup', async () => {
		fetchMock.mockResolvedValue(
			reply( 200, { success: true, message: '<img src=x onerror=alert(1)>' } )
		);
		fill();

		await submit();

		expect( $( '.whatcleads-success img' ) ).toBeNull();
		expect( $( '.whatcleads-success' ).textContent ).toBe( '<img src=x onerror=alert(1)>' );
	} );

	it( 'does not send twice while the first is on its way', async () => {
		let finish;
		fetchMock.mockReturnValue( new Promise( ( resolve ) => ( finish = resolve ) ) );
		fill();

		await submit();
		await submit();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( $( 'button[type="submit"]' ).disabled ).toBe( true );
		expect( $( 'button[type="submit"]' ).getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( $( '.whatcleads-status' ).textContent ).toBe( 'Sending…' );
		expect( $( '.whatcleads-status' ).className ).toContain( 'is-sending' );

		finish( reply( 200, { success: true, message: 'Thanks' } ) );
		await flush();
		expect( $( 'button[type="submit"]' ).disabled ).toBe( false );
	} );

	it( 'can be sent again after a failure', async () => {
		fetchMock.mockRejectedValueOnce( new Error( 'offline' ) );
		fill();

		await submit();
		expect( $( 'button[type="submit"]' ).disabled ).toBe( false );

		await submit();
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( $( '.whatcleads-success' ) ).not.toBeNull();
	} );
} );

describe( 'when something goes wrong', () => {
	beforeEach( () => {
		loadScript();
		fill();
	} );

	it( 'marks the fields the server names and moves focus to the first one', async () => {
		fetchMock.mockResolvedValue(
			reply( 400, {
				code: 'whatcleads_invalid_submission',
				message: 'Please check the form.',
				data: { status: 400, fields: { name: 'Please enter your name.', email: 'Please enter a valid email address.' } },
			} )
		);

		await submit();

		const email = $( '[name="email"]' );
		expect( $( '#whatcleads-form-1-name-error' ).textContent ).toBe( 'Please enter your name.' );
		expect( $( '#whatcleads-form-1-name-error' ).hidden ).toBe( false );
		expect( $( '[name="name"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( email.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( $( '#whatcleads-form-1-phone-error' ).hidden ).toBe( true );
		expect( document.activeElement ).toBe( $( '[name="name"]' ) );
		expect( $( '.whatcleads-status' ).textContent ).toBe( 'Please correct the marked fields.' );
		expect( $( '.whatcleads-status' ).className ).toContain( 'is-error' );
		expect( $( 'form' ).hidden ).toBe( false );
	} );

	it( 'ignores field names it does not have', async () => {
		fetchMock.mockResolvedValue(
			reply( 400, {
				code: 'whatcleads_invalid_submission',
				data: { status: 400, fields: { evil: 'x', 'name"]': 'y', email: 'Bad email.' } },
			} )
		);

		await submit();

		expect( $( '#whatcleads-form-1-email-error' ).textContent ).toBe( 'Bad email.' );
		expect( document.querySelectorAll( '[aria-invalid]' ).length ).toBe( 1 );
	} );

	it( 'shows the error as text, never as markup', async () => {
		fetchMock.mockResolvedValue(
			reply( 400, {
				code: 'whatcleads_invalid_submission',
				data: { status: 400, fields: { email: '<b>bold</b>' } },
			} )
		);

		await submit();

		expect( $( '#whatcleads-form-1-email-error b' ) ).toBeNull();
		expect( $( '#whatcleads-form-1-email-error' ).textContent ).toBe( '<b>bold</b>' );
	} );

	it( 'takes a field error away as soon as the visitor edits that field', async () => {
		fetchMock.mockResolvedValue(
			reply( 400, {
				code: 'whatcleads_invalid_submission',
				data: { status: 400, fields: { name: 'Needed.', email: 'Bad.' } },
			} )
		);
		await submit();

		$( '[name="email"]' ).dispatchEvent( new window.Event( 'input', { bubbles: true } ) );

		expect( $( '#whatcleads-form-1-email-error' ).hidden ).toBe( true );
		expect( $( '#whatcleads-form-1-email-error' ).textContent ).toBe( '' );
		expect( $( '[name="email"]' ).hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( $( '#whatcleads-form-1-name-error' ).hidden ).toBe( false );
	} );

	it( 'clears the errors of an earlier try before sending again', async () => {
		fetchMock
			.mockResolvedValueOnce(
				reply( 400, { code: 'whatcleads_invalid_submission', data: { fields: { email: 'Bad.' } } } )
			)
			.mockResolvedValueOnce( reply( 200, { success: true, message: 'Thanks' } ) );
		await submit();

		await submit();

		expect( $( '#whatcleads-form-1-email-error' ).hidden ).toBe( true );
		expect( $( '.whatcleads-status' ).textContent ).toBe( '' );
	} );

	it( 'shows our own plain message for a limit or a send failure', async () => {
		fetchMock.mockResolvedValue(
			reply( 429, {
				code: 'whatcleads_too_many_submissions',
				message: 'Too many submissions. Please wait a few minutes and try again.',
				data: { status: 429 },
			} )
		);

		await submit();

		expect( $( '.whatcleads-status' ).textContent ).toBe(
			'Too many submissions. Please wait a few minutes and try again.'
		);
		expect( $( '.whatcleads-status' ).className ).toContain( 'is-error' );
	} );

	it( 'does not show a message that did not come from this plugin', async () => {
		fetchMock.mockResolvedValue(
			reply( 403, { code: 'rest_forbidden', message: 'Blocked by SuperSecurity rule 42', data: { status: 403 } } )
		);

		await submit();

		expect( $( '.whatcleads-status' ).textContent ).toContain( 'could not be sent' );
		expect( $( '.whatcleads-status' ).textContent ).not.toContain( 'SuperSecurity' );
	} );

	it( 'says it could not be sent when the network fails', async () => {
		fetchMock.mockRejectedValue( new Error( 'offline' ) );

		await submit();

		expect( $( '.whatcleads-status' ).textContent ).toContain( 'check your connection' );
		expect( $( 'form' ).hidden ).toBe( false );
	} );

	it( 'says it could not be sent when the answer is not JSON', async () => {
		fetchMock.mockResolvedValue( reply( 502, undefined ) );

		await submit();

		expect( $( '.whatcleads-status' ).textContent ).toContain( 'check your connection' );
	} );

	it( 'does not treat a 200 without success as a success', async () => {
		fetchMock.mockResolvedValue( reply( 200, { message: 'hmm' } ) );

		await submit();

		expect( $( '.whatcleads-success' ) ).toBeNull();
		expect( $( 'form' ).hidden ).toBe( false );
	} );
} );

describe( 'the phone field', () => {
	/** A stand-in for intl-tel-input. */
	const makeLibrary = ( overrides = {} ) => {
		const instance = {
			promise: Promise.resolve(),
			isValidNumber: jest.fn( () => true ),
			getNumber: jest.fn( () => '+442079460958' ),
			getSelectedCountry: jest.fn( () => ( { iso2: 'gb' } ) ),
			setSelectedCountry: jest.fn(),
			...overrides,
		};
		const library = jest.fn( () => instance );

		return { library, instance };
	};

	/** Finishes loading everything the script added to <head>. */
	const finishLoading = async ( library ) => {
		if ( library ) {
			window.intlTelInput = library;
		}
		added.forEach( ( el ) => el.onload && el.onload() );
		await flush();
	};

	const touchPhone = async () => {
		$( '[name="phone"]' ).dispatchEvent( new window.Event( 'focus' ) );
		await flush();
	};

	beforeEach( () => {
		fetchMock.mockResolvedValue( reply( 200, { success: true, message: 'Thanks' } ) );
		loadScript();
	} );

	it( 'loads nothing until the visitor touches the phone field', () => {
		expect( added ).toHaveLength( 0 );
	} );

	it( 'loads the stylesheet and script from the plugin folder on first touch', async () => {
		await touchPhone();

		const urls = added.map( ( el ) => el.href || el.src );
		expect( urls ).toEqual( [
			ASSETS + 'vendor/intl-tel-input/css/intlTelInput.min.css',
			ASSETS + 'vendor/intl-tel-input/js/intlTelInput.min.js',
		] );
		expect( added[ 0 ].rel ).toBe( 'stylesheet' );
	} );

	it.each( [ 'focus', 'pointerdown', 'touchstart' ] )( 'starts loading on %s', async ( type ) => {
		$( '[name="phone"]' ).dispatchEvent( new window.Event( type ) );
		await flush();

		expect( added ).toHaveLength( 2 );
	} );

	it( 'loads it only once however often the field is touched', async () => {
		await touchPhone();
		await touchPhone();
		$( '[name="phone"]' ).dispatchEvent( new window.Event( 'pointerdown' ) );
		await flush();

		expect( added ).toHaveLength( 2 );
	} );

	it( 'shares one load between forms', async () => {
		document.body.innerHTML = MARKUP + MARKUP.replace( /whatcleads-form-1/g, 'whatcleads-form-2' );
		loadScript();

		document.querySelectorAll( '[name="phone"]' ).forEach( ( el ) => el.dispatchEvent( new window.Event( 'focus' ) ) );
		await flush();

		expect( added ).toHaveLength( 2 );
	} );

	it( 'does not load the library again when the page already has it', async () => {
		const { library } = makeLibrary();
		window.intlTelInput = library;

		await touchPhone();

		expect( added ).toHaveLength( 0 );
		expect( library ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'turns the field into a country-aware field that starts on the browser\'s region', async () => {
		const { library } = makeLibrary();
		jest.spyOn( window.navigator, 'languages', 'get' ).mockReturnValue( [ 'en-GB', 'en' ] );
		await touchPhone();

		await finishLoading( library );

		expect( library ).toHaveBeenCalledTimes( 1 );
		const [ input, options ] = library.mock.calls[ 0 ];
		expect( input ).toBe( $( '[name="phone"]' ) );
		expect( options.initialCountry ).toBe( 'gb' );
		expect( options.separateDialCode ).toBe( true );
		expect( typeof options.loadUtils ).toBe( 'function' );
		expect( options.initialCountryLookup ).toBeUndefined();
	} );

	it.each( [
		[ [ 'de-AT', 'de' ], 'at' ],
		[ [ 'pt_BR' ], 'br' ],
		[ [ 'fr' ], 'us' ],
		[ [ 'en' ], 'us' ],
		[ [ 'zh-Hans-CN' ], 'us' ],
		[ [], 'us' ],
	] )( 'picks the starting country from %j', async ( languages, expected ) => {
		const { library } = makeLibrary();
		jest.spyOn( window.navigator, 'languages', 'get' ).mockReturnValue( languages );
		await touchPhone();

		await finishLoading( library );

		expect( library.mock.calls[ 0 ][ 1 ].initialCountry ).toBe( expected );
	} );

	it( 'never asks a web service where the visitor is', async () => {
		const { library } = makeLibrary();
		await touchPhone();
		await finishLoading( library );

		expect( fetchMock ).not.toHaveBeenCalled();
		expect( JSON.stringify( library.mock.calls[ 0 ][ 1 ] ) ).not.toMatch( /lookup|ipinfo|geo/i );
	} );

	it( 'sends the international number the library gives', async () => {
		const { library, instance } = makeLibrary();
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( instance.getNumber ).toHaveBeenCalled();
		expect( sentBody().phone ).toBe( '+442079460958' );
	} );

	it( 'does not accept a number the library says is wrong', async () => {
		const { library } = makeLibrary( { isValidNumber: jest.fn( () => false ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '123' } );

		await submit();

		expect( fetchMock ).not.toHaveBeenCalled();
		expect( $( '#whatcleads-form-1-phone-error' ).textContent ).toBe( 'Please enter a valid phone number.' );
		expect( $( '[name="phone"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( $( '[name="phone"]' ) );
		expect( $( 'button[type="submit"]' ).disabled ).toBe( false );
	} );

	it( 'sends what was typed when the library cannot tell yet', async () => {
		const { library } = makeLibrary( { isValidNumber: jest.fn( () => null ), getNumber: jest.fn( () => '' ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '020 7946 0958' );
	} );

	// The real library throws (it does not return null) until its number
	// rules have loaded. A check against the real library showed this.
	it( 'sends what was typed when the library throws because its rules are missing', async () => {
		const missing = () => {
			throw new Error( 'intlTelInput.utils is required' );
		};
		const { library } = makeLibrary( { isValidNumber: jest.fn( missing ), getNumber: jest.fn( missing ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '020 7946 0958' );
		expect( $( '.whatcleads-success' ) ).not.toBeNull();
	} );

	it( 'sends what was typed when only getNumber throws', async () => {
		const { library } = makeLibrary( {
			getNumber: jest.fn( () => {
				throw new Error( 'boom' );
			} ),
		} );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '020 7946 0958' );
	} );

	it( 'falls back to the United States when the browser region is not a country the library knows', async () => {
		const { library, instance } = makeLibrary( { getSelectedCountry: jest.fn( () => null ) } );
		await touchPhone();

		await finishLoading( library );

		expect( instance.setSelectedCountry ).toHaveBeenCalledWith( 'us' );
	} );

	it( 'leaves the chosen country alone when there is one', async () => {
		const { library, instance } = makeLibrary();
		await touchPhone();

		await finishLoading( library );

		expect( instance.setSelectedCountry ).not.toHaveBeenCalled();
	} );

	it( 'still works if the library has no way to set a country', async () => {
		const { library } = makeLibrary( {
			getSelectedCountry: jest.fn( () => null ),
			setSelectedCountry: undefined,
		} );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '+44 20 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '+442079460958' );
	} );

	it( 'does not ask the library about an empty phone field', async () => {
		const { library, instance } = makeLibrary( { isValidNumber: jest.fn( () => false ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '   ' } );

		await submit();

		expect( instance.isValidNumber ).not.toHaveBeenCalled();
		expect( sentBody().phone ).toBe( '' );
	} );

	it( 'sends the number as typed if the library fails to load', async () => {
		await touchPhone();
		added.forEach( ( el ) => el.onerror && el.onerror() );
		await flush();
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '020 7946 0958' );
		expect( $( '.whatcleads-success' ) ).not.toBeNull();
	} );

	it( 'does not try the library again after it failed to load', async () => {
		document.body.innerHTML = MARKUP + MARKUP.replace( /whatcleads-form-1/g, 'whatcleads-form-2' );
		loadScript();
		const phones = document.querySelectorAll( '[name="phone"]' );

		phones[ 0 ].dispatchEvent( new window.Event( 'focus' ) );
		await flush();
		added.forEach( ( el ) => el.onerror && el.onerror() );
		await flush();
		phones[ 1 ].dispatchEvent( new window.Event( 'focus' ) );
		await flush();

		expect( added ).toHaveLength( 2 );
	} );

	it( 'carries on with a plain field if the library breaks while starting', async () => {
		const library = jest.fn( () => {
			throw new Error( 'boom' );
		} );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '020 7946 0958' );
	} );

	it( 'works with a library that gives no ready signal', async () => {
		const { library } = makeLibrary( { promise: undefined } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '+44 20 7946 0958' } );

		await submit();

		expect( sentBody().phone ).toBe( '+442079460958' );
	} );

	it( 'waits for the number rules to load before it reads the number', async () => {
		let ready;
		const { library, instance } = makeLibrary( { promise: new Promise( ( resolve ) => ( ready = resolve ) ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( instance.getNumber ).not.toHaveBeenCalled();

		ready();
		await flush();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( sentBody().phone ).toBe( '+442079460958' );
	} );

	it( 'does not wait for ever if the number rules never load', async () => {
		jest.useFakeTimers();
		const { library } = makeLibrary( { promise: new Promise( () => {} ) } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '020 7946 0958' } );

		await submit();
		expect( fetchMock ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 3000 );
		await flush();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not leave its waiting timer running once the number rules are ready', async () => {
		jest.useFakeTimers();
		const { library } = makeLibrary();
		await touchPhone();
		await finishLoading( library );
		fill();

		await submit();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( jest.getTimerCount() ).toBe( 0 );
	} );

	it( 'carries on if the number rules fail to load', async () => {
		const failing = Promise.reject( new Error( 'no utils' ) );
		failing.catch( () => {} ); // So a test that never reaches it does not crash the runner.
		const { library } = makeLibrary( { promise: failing } );
		await touchPhone();
		await finishLoading( library );
		fill( { phone: '+44 20 7946 0958' } );

		await submit();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads the number rules from the plugin folder', async () => {
		const { library } = makeLibrary();
		await touchPhone();
		await finishLoading( library );

		// Jest cannot fetch a web address, so the load fails here, and the
		// failure names the address the script asked for.
		await expect( library.mock.calls[ 0 ][ 1 ].loadUtils() ).rejects.toThrow(
			ASSETS + 'vendor/intl-tel-input/js/utils.js'
		);
	} );

	it( 'still works on a form that has no phone field', async () => {
		document.body.innerHTML = MARKUP;
		$( '.whatcleads-field-phone' ).remove();
		expect( () => loadScript() ).not.toThrow();
		fill();

		await submit();

		expect( sentBody().phone ).toBe( '' );
		expect( $( '.whatcleads-success' ) ).not.toBeNull();
	} );
} );