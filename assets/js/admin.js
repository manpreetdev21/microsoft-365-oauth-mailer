/* global m365omL10n */
( function () {
	'use strict';

	function onReady( fn ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	function confirmOn( id, message ) {
		var button = document.getElementById( id );

		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function ( event ) {
			if ( ! window.confirm( message ) ) {
				event.preventDefault();
			}
		} );
	}

	onReady( function () {
		// Copy the redirect URI.
		var copyButton = document.getElementById( 'm365om-copy-redirect' );
		var field = document.getElementById( 'm365om-redirect-uri' );

		if ( copyButton && field ) {
			copyButton.addEventListener( 'click', function () {
				field.select();
				field.setSelectionRange( 0, field.value.length );

				var done = function ( ok ) {
					copyButton.textContent = ok ? m365omL10n.copied : m365omL10n.copyFailed;
					window.setTimeout( function () {
						copyButton.textContent = m365omL10n.copyLabel;
					}, 2000 );
				};

				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( field.value ).then(
						function () {
							done( true );
						},
						function () {
							done( false );
						}
					);
					return;
				}

				try {
					done( document.execCommand( 'copy' ) );
				} catch ( e ) {
					done( false );
				}
			} );
		}

		// Reveal the client secret being typed (never a stored value).
		var toggle = document.getElementById( 'm365om-toggle-secret' );
		var secret = document.getElementById( 'm365om_client_secret' );

		if ( toggle && secret ) {
			toggle.addEventListener( 'click', function () {
				var hidden = 'password' === secret.type;

				secret.type = hidden ? 'text' : 'password';
				toggle.textContent = hidden ? m365omL10n.hide : m365omL10n.show;
				toggle.setAttribute( 'aria-pressed', hidden ? 'true' : 'false' );
				secret.focus();
			} );
		}

		confirmOn( 'm365om-disconnect', m365omL10n.disconnect );
		confirmOn( 'm365om-clear-log', m365omL10n.clearLog );
	} );
}() );
