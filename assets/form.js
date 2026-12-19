/**
 * Front-end script for the WhatConverts form (shortcode and block).
 *
 * Plain JavaScript, no build step, and no libraries except the phone field,
 * which is loaded only when a visitor first touches that field.
 *
 * What it does:
 *  - Sends the form to the plugin's REST route as JSON.
 *  - Shows the result (thank-you message, a message per field, or a general error).
 *  - Turns the phone field into an international number field (intl-tel-input)
 *    and sends the number in international (E.164) form. If that library
 *    cannot load, the phone number is sent as typed and the server copes.
 *
 * Privacy: the address sent as the page the form was on has no query string
 * and no fragment, because those can hold personal data.
 *
 * Nothing here runs without the markup from FormRenderer.php, which also
 * supplies the settings in the data-whatcleads-config attribute.
 */
( function () {
	'use strict';

	const WRAP_SELECTOR = '.whatcleads-form-wrap';
	const FIELDS = [ 'name', 'email', 'phone', 'message' ];
	const LIBRARY_DIR = 'vendor/intl-tel-input/';
	// Longest wait for the phone library's number rules before sending anyway.
	const READY_TIMEOUT_MS = 3000;

	// One load of the phone library per page, shared by every form on it.
	let libraryPromise = null;

	/**
	 * Adds a stylesheet or script and resolves when it has loaded.
	 *
	 * @param {string} tag 'link' or 'script'.
	 * @param {string} url File to load.
	 * @return {Promise<void>} Rejects if the file cannot be loaded.
	 */
	function addFile( tag, url ) {
		return new Promise( function ( resolve, reject ) {
			const el = document.createElement( tag );

			el.onload = function () {
				resolve();
			};
			el.onerror = function () {
				el.parentNode?.removeChild( el );
				reject( new Error( 'Could not load ' + url ) );
			};

			if ( 'link' === tag ) {
				el.rel = 'stylesheet';
				el.href = url;
			} else {
				el.src = url;
			}

			document.head.appendChild( el );
		} );
	}

	/**
	 * Loads the phone library once. Resolves with its function, or with null
	 * if it could not be loaded (the field then stays a plain text field).
	 *
	 * @param {string} assetsUrl Folder holding the plugin's front-end files.
	 * @return {Promise<Function|null>} The library or null.
	 */
	function loadLibrary( assetsUrl ) {
		if ( ! libraryPromise ) {
			if ( 'function' === typeof window.intlTelInput ) {
				libraryPromise = Promise.resolve( window.intlTelInput );
			} else {
				const base = assetsUrl + LIBRARY_DIR;

				libraryPromise = Promise.all( [
					addFile( 'link', base + 'css/intlTelInput.min.css' ),
					addFile( 'script', base + 'js/intlTelInput.min.js' ),
				] ).then(
					function () {
						return 'function' === typeof window.intlTelInput
							? window.intlTelInput
							: null;
					},
					function () {
						return null;
					}
				);
			}
		}

		return libraryPromise;
	}

	/**
	 * The country to start the phone field on: the region of the browser's
	 * language (en-GB gives gb), or the United States. No network request.
	 *
	 * @return {string} Two-letter lower case country code.
	 */
	function guessCountry() {
		const languages = window.navigator.languages || [
			window.navigator.language,
		];

		for ( let i = 0; i < languages.length; i++ ) {
			const match = /^[A-Za-z]{2,3}[-_]([A-Za-z]{2})$/.exec(
				languages[ i ] || ''
			);

			if ( match ) {
				return match[ 1 ].toLowerCase();
			}
		}

		return 'us';
	}

	/**
	 * Makes one form work.
	 *
	 * @param {HTMLElement} wrap The element with the form and its settings.
	 */
	function initForm( wrap ) {
		if ( wrap.getAttribute( 'data-whatcleads-ready' ) ) {
			return;
		}

		let config;
		try {
			config = JSON.parse(
				wrap.getAttribute( 'data-whatcleads-config' ) || ''
			);
		} catch {
			return;
		}

		const form = wrap.querySelector( 'form' );
		if ( ! config || ! config.endpoint || ! form ) {
			return;
		}
		wrap.setAttribute( 'data-whatcleads-ready', '1' );

		const strings = config.strings || {};
		const status = form.querySelector( '.whatcleads-status' );
		const button = form.querySelector( 'button[type="submit"]' );
		const phone = form.querySelector( '[name="phone"]' );
		let sending = false;
		let iti = null;
		let itiReady = Promise.resolve();

		/**
		 * @param {string} name Field name.
		 * @return {HTMLElement|null} The field's input or textarea.
		 */
		function control( name ) {
			return form.querySelector( '[name="' + name + '"]' );
		}

		/**
		 * @param {string} name Field name.
		 * @return {HTMLElement|null} The place for that field's error text.
		 */
		function errorPlace( name ) {
			const el = control( name );
			const id = el ? el.getAttribute( 'aria-describedby' ) : '';

			return id ? document.getElementById( id ) : null;
		}

		function clearFieldError( name ) {
			const place = errorPlace( name );
			const el = control( name );

			if ( place ) {
				place.textContent = '';
				place.hidden = true;
			}
			if ( el ) {
				el.removeAttribute( 'aria-invalid' );
			}
		}

		function showFieldError( name, message ) {
			const place = errorPlace( name );
			const el = control( name );

			if ( place ) {
				place.textContent = message;
				place.hidden = false;
			}
			if ( el ) {
				el.setAttribute( 'aria-invalid', 'true' );
			}
		}

		function clearAllErrors() {
			FIELDS.forEach( clearFieldError );
			setStatus( '', '' );
		}

		/**
		 * @param {string} text  Message, or an empty string to clear it.
		 * @param {string} state '', 'sending' or 'error'.
		 */
		function setStatus( text, state ) {
			if ( ! status ) {
				return;
			}
			status.textContent = text;
			status.className =
				'whatcleads-status' + ( state ? ' is-' + state : '' );
		}

		function setSending( on ) {
			sending = on;
			if ( button ) {
				button.disabled = on;
				button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			}
		}

		// Typing in a field removes its error.
		FIELDS.forEach( function ( name ) {
			const el = control( name );
			if ( el ) {
				el.addEventListener( 'input', function () {
					clearFieldError( name );
				} );
			}
		} );

		// The phone library loads the first time someone touches the phone field.
		if ( phone ) {
			const start = function () {
				phone.removeEventListener( 'focus', start );
				phone.removeEventListener( 'pointerdown', start );
				phone.removeEventListener( 'touchstart', start );
				startPhoneField();
			};
			phone.addEventListener( 'focus', start );
			phone.addEventListener( 'pointerdown', start );
			phone.addEventListener( 'touchstart', start );
		}

		function startPhoneField() {
			const assetsUrl = config.assetsUrl || '';

			loadLibrary( assetsUrl ).then( function ( library ) {
				if ( ! library || iti ) {
					return;
				}

				try {
					iti = library( phone, {
						initialCountry: guessCountry(),
						separateDialCode: true,
						loadUtils() {
							return import(
								assetsUrl + LIBRARY_DIR + 'js/utils.js'
							);
						},
					} );
					useDefaultCountry( iti );
					itiReady = iti.promise
						? iti.promise.then(
								function () {},
								function () {}
							)
						: Promise.resolve();
				} catch {
					// The field stays a plain text field.
					iti = null;
				}
			} );
		}

		/**
		 * The browser's region may not be a country the library knows (it
		 * then ignores it and selects nothing, and every national number would
		 * look wrong). Start on the United States instead.
		 *
		 * @param {Object} instance The phone field.
		 */
		function useDefaultCountry( instance ) {
			try {
				if ( ! instance.getSelectedCountry() ) {
					instance.setSelectedCountry( 'us' );
				}
			} catch {
				// Nothing to do: the visitor can still pick a country.
			}
		}

		/**
		 * Waits (not long) until the phone library knows its number rules.
		 *
		 * @return {Promise<void>} Always resolves.
		 */
		function whenPhoneReady() {
			let timer;

			return Promise.race( [
				itiReady,
				new Promise( function ( resolve ) {
					timer = window.setTimeout( resolve, READY_TIMEOUT_MS );
				} ),
			] ).then( function () {
				window.clearTimeout( timer );
			} );
		}

		/**
		 * The phone number to send: international form when the library can
		 * give it, otherwise what was typed.
		 *
		 * @return {{value: string}|{error: string}} The number, or a problem.
		 */
		function readPhone() {
			const typed = phone ? phone.value.trim() : '';

			if ( ! iti || '' === typed ) {
				return { value: typed };
			}

			// The library throws, rather than answering, when it has not got
			// its number rules (they are a separate, larger file). In that case
			// the number goes as typed and the server does what it can.
			try {
				if ( false === iti.isValidNumber() ) {
					return { error: strings.invalidPhone || '' };
				}

				return { value: iti.getNumber() || typed };
			} catch {
				return { value: typed };
			}
		}

		/**
		 * @return {string} The page address without query string or fragment.
		 */
		function pageUrl() {
			return window.location.origin + window.location.pathname;
		}

		function showSuccess( message ) {
			const box = document.createElement( 'div' );

			box.className = 'whatcleads-success';
			box.setAttribute( 'role', 'status' );
			box.setAttribute( 'tabindex', '-1' );
			box.textContent = message;

			setStatus( '', '' );
			form.hidden = true;
			wrap.insertBefore( box, form );
			box.focus();
		}

		/**
		 * @param {Object} fields Field name to message, from the server.
		 */
		function showFieldErrors( fields ) {
			let first = null;

			FIELDS.forEach( function ( name ) {
				if ( 'string' === typeof fields[ name ] ) {
					showFieldError( name, fields[ name ] );
					first = first || control( name );
				}
			} );

			setStatus( strings.fixFields || '', 'error' );
			if ( first ) {
				first.focus();
			}
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			if ( sending ) {
				return;
			}

			clearAllErrors();
			setSending( true );
			setStatus( strings.sending || '', 'sending' );

			whenPhoneReady()
				.then( function () {
					const number = readPhone();

					if ( number.error ) {
						showFieldError( 'phone', number.error );
						setStatus( strings.fixFields || '', 'error' );
						phone.focus();
						return null;
					}

					const data = {};
					Array.from( new window.FormData( form ).entries() ).forEach(
						function ( pair ) {
							data[ pair[ 0 ] ] = pair[ 1 ];
						}
					);
					data.phone = number.value;
					data.page_url = pageUrl();

					return window
						.fetch( config.endpoint, {
							method: 'POST',
							headers: { 'Content-Type': 'application/json' },
							body: JSON.stringify( data ),
						} )
						.then( function ( response ) {
							return response.json().then(
								function ( body ) {
									return { ok: response.ok, body };
								},
								function () {
									return { ok: false, body: null };
								}
							);
						} );
				} )
				.then( function ( result ) {
					if ( ! result ) {
						return;
					}

					const body = result.body;

					if ( result.ok && body && true === body.success ) {
						showSuccess( body.message || '' );
						return;
					}

					const fields = body && body.data && body.data.fields;
					if ( fields && 'object' === typeof fields ) {
						showFieldErrors( fields );
						return;
					}

					// Only our own plain messages are shown. Anything else
					// (a security plugin's page, WordPress's own error) is
					// not something to put in front of a visitor.
					const ours =
						body &&
						'string' === typeof body.code &&
						0 === body.code.indexOf( 'whatcleads_' );
					setStatus(
						ours && body.message
							? body.message
							: strings.networkError || '',
						'error'
					);
				} )
				.catch( function () {
					setStatus( strings.networkError || '', 'error' );
				} )
				.then( function () {
					setSending( false );
				} );
		} );
	}

	function initAll() {
		const wraps = document.querySelectorAll( WRAP_SELECTOR );

		Array.prototype.forEach.call( wraps, initForm );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', initAll );
	} else {
		initAll();
	}
} )();
