/**
 * Asks "temporarily or permanently?" when someone clicks Deactivate for this
 * plugin on the Plugins screen.
 *
 * Plain JavaScript, no build step. Without it (or if anything here fails) the
 * normal Deactivate link works as WordPress made it, so the prompt can never
 * get in the way of deactivating.
 *
 * The two choices are ordinary links, so nothing here navigates by itself:
 *  - "Deactivate temporarily" is the row's own Deactivate link. Settings and
 *    queued submissions are kept.
 *  - "Remove permanently" goes to the plugin's own address that deactivates and
 *    deletes it (see DeactivationPrompt.php). Deleting runs uninstall, which
 *    removes everything the plugin stored.
 *
 * The page supplies window.whatcleadsDeactivate: { basename, removeUrl,
 * strings }. Bulk deactivation (the checkbox actions) is not intercepted; it
 * deactivates and keeps the data.
 */
( function () {
	'use strict';

	const config = window.whatcleadsDeactivate;

	if (
		! config ||
		! config.basename ||
		! config.removeUrl ||
		! config.strings ||
		'function' !== typeof window.HTMLDialogElement
	) {
		return;
	}

	const strings = config.strings;

	/**
	 * A heading, paragraph or link made with text only (never markup).
	 *
	 * @param {string} tag  Element name.
	 * @param {string} text Its text.
	 * @param {string} cls  Optional class name.
	 * @return {HTMLElement} The element.
	 */
	function make( tag, text, cls ) {
		const el = document.createElement( tag );
		el.textContent = text;
		if ( cls ) {
			el.className = cls;
		}
		return el;
	}

	/**
	 * One choice: a link that looks like a button, with a line explaining it.
	 *
	 * @param {string} label       The button's text.
	 * @param {string} description What happens.
	 * @param {string} url         Where it goes.
	 * @param {string} cls         Button classes.
	 * @return {HTMLElement} The choice.
	 */
	function choice( label, description, url, cls ) {
		const wrap = document.createElement( 'div' );
		wrap.className = 'whatcleads-deactivate-choice';

		const link = make( 'a', label, cls );
		link.href = url;
		wrap.appendChild( link );
		wrap.appendChild( make( 'p', description ) );

		return wrap;
	}

	/**
	 * Opens the prompt.
	 *
	 * @param {HTMLAnchorElement} deactivateLink The row's Deactivate link.
	 */
	function openPrompt( deactivateLink ) {
		const dialog = document.createElement( 'dialog' );
		dialog.className = 'whatcleads-deactivate-dialog';
		dialog.setAttribute( 'aria-labelledby', 'whatcleads-deactivate-title' );

		const title = make( 'h2', strings.title );
		title.id = 'whatcleads-deactivate-title';
		dialog.appendChild( title );

		dialog.appendChild(
			choice(
				strings.keepLabel,
				strings.keepText,
				deactivateLink.href,
				'button button-primary'
			)
		);
		dialog.appendChild(
			choice(
				strings.removeLabel,
				strings.removeText,
				config.removeUrl,
				'button whatcleads-deactivate-remove'
			)
		);

		const cancel = make( 'button', strings.cancelLabel, 'button-link' );
		cancel.type = 'button';
		cancel.addEventListener( 'click', function () {
			dialog.close();
		} );
		dialog.appendChild( cancel );

		// A click on the dimmed area around the box closes it.
		dialog.addEventListener( 'click', function ( event ) {
			if ( event.target === dialog ) {
				dialog.close();
			}
		} );

		// Take it out of the page when it closes, so the next click starts fresh.
		dialog.addEventListener( 'close', function () {
			dialog.remove();
		} );

		document.body.appendChild( dialog );
		dialog.showModal();
		cancel.focus();
	}

	document.addEventListener( 'click', function ( event ) {
		// Let "open in a new tab" and similar clicks work as usual.
		if (
			event.defaultPrevented ||
			0 !== event.button ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey ||
			! ( event.target instanceof window.Element )
		) {
			return;
		}

		const link = event.target.closest( 'tr[data-plugin] .deactivate a' );

		if (
			! link ||
			link.closest( 'tr' ).dataset.plugin !== config.basename
		) {
			return;
		}

		if (
			'function' !== typeof document.createElement( 'dialog' ).showModal
		) {
			return;
		}

		event.preventDefault();
		openPrompt( link );
	} );
} )();
