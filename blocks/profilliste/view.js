/**
 * Frontend der „Entra-Profilliste“: Suche, Auswahllisten und Seitenlinks ohne Neuladen.
 *
 * Gefiltert und geblättert wird auf dem Server über GET-Parameter je Block (Präfix in data-praefix, z. B. liste1_).
 * Ohne JavaScript ist das ein normales Formular mit Seitenlinks. Das Skript lädt dieselbe Adresse im Hintergrund,
 * tauscht nur das Ergebnis des Blocks aus und schreibt die Adresse in den Verlauf (Neuladen behält den Stand). Schlägt
 * das Laden fehl, wird die Adresse normal aufgerufen. Texte kommen vom Server, das Skript braucht keine Übersetzungen.
 *
 * @package HbaesAzureSync
 */

( function () {
	'use strict';

	/**
	 * Verbindet Formular und Seitenlinks eines Blocks.
	 *
	 * @param {HTMLElement} block Wrapper des Blocks.
	 */
	function einrichten( block ) {
		const nummer = block.dataset.liste;
		const praefix = block.dataset.praefix;
		if ( ! nummer || ! praefix ) {
			return;
		}
		const formular = block.querySelector( '.hbaes-azuresync-profilliste-filter' );
		let laufend = null;
		let zeitgeber = null;

		block.classList.add( 'hbaes-azuresync-profilliste-js' );

		/**
		 * Adresse mit den Eingaben dieses Blocks (Seite 1), andere Parameter bleiben.
		 *
		 * @return {URL} Adresse.
		 */
		function adresse() {
			const url = new URL( window.location.href );
			Array.from( url.searchParams.keys() )
				.filter( ( name ) => name.indexOf( praefix ) === 0 )
				.forEach( ( name ) => url.searchParams.delete( name ) );
			if ( formular ) {
				new FormData( formular ).forEach( ( wert, name ) => {
					if ( name.indexOf( praefix ) === 0 && wert !== '' ) {
						url.searchParams.set( name, wert );
					}
				} );
			}
			return url;
		}

		/**
		 * Lädt die Seite zu einer Adresse und übernimmt Ergebnis und Anzahl dieses Blocks.
		 *
		 * @param {URL}     url      Adresse.
		 * @param {boolean} scrollen Danach an den Anfang des Blocks scrollen (Seitenwechsel).
		 */
		function laden( url, scrollen ) {
			if ( laufend ) {
				laufend.abort();
			}
			laufend = new AbortController();
			block.setAttribute( 'aria-busy', 'true' );
			window
				.fetch( url.toString(), { credentials: 'same-origin', signal: laufend.signal } )
				.then( ( antwort ) => {
					if ( ! antwort.ok ) {
						throw new Error( String( antwort.status ) );
					}
					return antwort.text();
				} )
				.then( ( text ) => {
					const seite = new window.DOMParser().parseFromString( text, 'text/html' );
					const neu = seite.querySelector( '.wp-block-hbaes-azuresync-profilliste[data-liste="' + nummer + '"]' );
					const neuErgebnis = neu && neu.querySelector( '.hbaes-azuresync-profilliste-ergebnis' );
					const altErgebnis = block.querySelector( '.hbaes-azuresync-profilliste-ergebnis' );
					if ( ! neuErgebnis || ! altErgebnis ) {
						throw new Error( 'Block fehlt' );
					}
					altErgebnis.replaceWith( document.importNode( neuErgebnis, true ) );
					// Die Anzahl ist eine Statusmeldung (role=status): nur den Text tauschen, damit sie angesagt wird.
					const neuAnzahl = neu.querySelector( '.hbaes-azuresync-profilliste-anzahl' );
					const altAnzahl = block.querySelector( '.hbaes-azuresync-profilliste-anzahl' );
					if ( neuAnzahl && altAnzahl ) {
						altAnzahl.textContent = neuAnzahl.textContent;
					}
					window.history.replaceState( null, '', url.toString() );
					block.removeAttribute( 'aria-busy' );
					if ( scrollen ) {
						block.scrollIntoView( { block: 'start', behavior: 'smooth' } );
					}
				} )
				.catch( ( fehler ) => {
					if ( fehler && fehler.name === 'AbortError' ) {
						return;
					}
					window.location.href = url.toString();
				} );
		}

		if ( formular ) {
			formular.addEventListener( 'submit', ( ereignis ) => {
				ereignis.preventDefault();
				window.clearTimeout( zeitgeber );
				laden( adresse(), false );
			} );
			formular.addEventListener( 'input', ( ereignis ) => {
				if ( ! ereignis.target.classList.contains( 'hbaes-azuresync-profilliste-suche' ) ) {
					return;
				}
				window.clearTimeout( zeitgeber );
				zeitgeber = window.setTimeout( () => laden( adresse(), false ), 300 );
			} );
			formular.addEventListener( 'change', ( ereignis ) => {
				if ( ereignis.target.classList.contains( 'hbaes-azuresync-profilliste-auswahl' ) ) {
					window.clearTimeout( zeitgeber );
					laden( adresse(), false );
				}
			} );
		}

		block.addEventListener( 'click', ( ereignis ) => {
			const link = ereignis.target.closest( 'a.hbaes-azuresync-profilliste-seite' );
			if ( ! link || ereignis.ctrlKey || ereignis.metaKey || ereignis.shiftKey || ereignis.button !== 0 ) {
				return;
			}
			ereignis.preventDefault();
			laden( new URL( link.href, window.location.href ), true );
		} );
	}

	function starten() {
		document.querySelectorAll( '.wp-block-hbaes-azuresync-profilliste' ).forEach( einrichten );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', starten );
	} else {
		starten();
	}
} )();
