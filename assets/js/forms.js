/**
 * FGR Ticketsystem – Formular-Helfer für Backend und Kundenportal.
 *
 * 1. Anhänge: gewählte Dateien werden als Liste angezeigt und lassen sich
 *    einzeln wieder entfernen. Mehrmaliges Auswählen ergänzt die Liste,
 *    statt die vorherige Auswahl zu ersetzen.
 * 2. Doppeltes Absenden: Formulare mit data-fgr-ts-once lassen sich nur
 *    einmal abschicken (Button gesperrt, „Wird gesendet …“).
 */
( function () {
	'use strict';

	function formatSize( bytes ) {
		if ( bytes >= 1048576 ) {
			return ( bytes / 1048576 ).toFixed( 1 ).replace( '.', ',' ) + ' MB';
		}
		return Math.max( 1, Math.round( bytes / 1024 ) ) + ' KB';
	}

	function fileKey( f ) {
		return f.name + '|' + f.size + '|' + f.lastModified;
	}

	function canUseDataTransfer() {
		try {
			return typeof DataTransfer !== 'undefined' && !! new DataTransfer().items;
		} catch ( e ) {
			return false;
		}
	}

	function setupFileInput( input ) {
		var list = document.createElement( 'ul' );
		list.className = 'fgr-ts-file-list';
		input.insertAdjacentElement( 'afterend', list );

		// Ohne DataTransfer (sehr alte Browser): wenigstens alles abwählen können.
		if ( ! canUseDataTransfer() ) {
			var clear = document.createElement( 'button' );
			clear.type = 'button';
			clear.className = 'fgr-ts-file-clear';
			clear.textContent = 'Auswahl leeren';
			clear.hidden = true;
			clear.addEventListener( 'click', function () {
				input.value = '';
				clear.hidden = true;
			} );
			list.insertAdjacentElement( 'afterend', clear );
			input.addEventListener( 'change', function () {
				clear.hidden = ! input.files.length;
			} );
			return;
		}

		var selected = [];

		function sync() {
			var dt = new DataTransfer();
			selected.forEach( function ( f ) {
				dt.items.add( f );
			} );
			input.files = dt.files;

			list.innerHTML = '';
			selected.forEach( function ( f, i ) {
				var li = document.createElement( 'li' );
				var name = document.createElement( 'span' );
				name.textContent = f.name + ' (' + formatSize( f.size ) + ')';
				var remove = document.createElement( 'button' );
				remove.type = 'button';
				remove.className = 'fgr-ts-file-remove';
				remove.textContent = 'entfernen';
				remove.setAttribute( 'aria-label', f.name + ' entfernen' );
				remove.addEventListener( 'click', function () {
					selected.splice( i, 1 );
					sync();
				} );
				li.appendChild( name );
				li.appendChild( document.createTextNode( ' ' ) );
				li.appendChild( remove );
				list.appendChild( li );
			} );
			list.hidden = ! selected.length;
		}

		input.addEventListener( 'change', function () {
			var known = selected.map( fileKey );
			Array.prototype.forEach.call( input.files, function ( f ) {
				if ( known.indexOf( fileKey( f ) ) === -1 ) {
					selected.push( f );
				}
			} );
			sync();
		} );

		sync();
	}

	function setupOnce( form ) {
		form.addEventListener( 'submit', function ( e ) {
			if ( e.defaultPrevented ) {
				return; // z. B. von einer anderen Prüfung abgebrochen
			}
			if ( form.getAttribute( 'data-fgr-ts-sending' ) ) {
				e.preventDefault();
				return;
			}
			form.setAttribute( 'data-fgr-ts-sending', '1' );
			// Erst nach dem Absenden sperren, sonst fehlt der Wert des geklickten Buttons.
			setTimeout( function () {
				form.querySelectorAll( 'button[type="submit"], input[type="submit"]' ).forEach( function ( b ) {
					b.disabled = true;
					if ( b.tagName === 'BUTTON' ) {
						b.setAttribute( 'data-fgr-ts-label', b.textContent );
						b.textContent = 'Wird gesendet …';
					}
				} );
			}, 0 );
		} );
	}

	// Zurück-Taste (Seite aus dem Browser-Cache): Formulare wieder freigeben.
	window.addEventListener( 'pageshow', function ( e ) {
		if ( ! e.persisted ) {
			return;
		}
		document.querySelectorAll( 'form[data-fgr-ts-sending]' ).forEach( function ( form ) {
			form.removeAttribute( 'data-fgr-ts-sending' );
			form.querySelectorAll( '[data-fgr-ts-label]' ).forEach( function ( b ) {
				b.disabled = false;
				b.textContent = b.getAttribute( 'data-fgr-ts-label' );
			} );
		} );
	} );

	function init() {
		document.querySelectorAll( 'form[data-fgr-ts-once]' ).forEach( setupOnce );
		document.querySelectorAll( 'form[data-fgr-ts-once] input[type="file"]' ).forEach( setupFileInput );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
