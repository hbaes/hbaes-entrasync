/**
 * Frontend der „Entra-Profilliste“: Suche und Auswahllisten blenden Einträge ohne Neuladen aus.
 *
 * Jeder Eintrag trägt data-suche (Name, Position, Abteilung, Ort in Kleinbuchstaben) und je
 * Auswahlliste data-<feld>. Die Texte kommen vom Server, das Skript braucht keine Übersetzungen.
 *
 * @package HbaesAzureSync
 */

( function () {
	'use strict';

	/**
	 * Verbindet Suche und Auswahl eines Blocks mit seinen Einträgen.
	 *
	 * @param {HTMLElement} block Wrapper des Blocks.
	 */
	function einrichten( block ) {
		const suche = block.querySelector( '.hbaes-azuresync-profilliste-suche' );
		const auswahl = Array.from( block.querySelectorAll( '.hbaes-azuresync-profilliste-auswahl' ) );
		const eintraege = Array.from( block.querySelectorAll( '.hbaes-azuresync-profilliste-eintrag' ) );
		const leer = block.querySelector( '.hbaes-azuresync-profilliste-leer' );

		function filtern() {
			const woerter = suche ? suche.value.toLowerCase().split( /\s+/ ).filter( Boolean ) : [];
			let sichtbar = 0;
			eintraege.forEach( ( eintrag ) => {
				const text = eintrag.dataset.suche || '';
				let passt = woerter.every( ( wort ) => text.indexOf( wort ) !== -1 );
				auswahl.forEach( ( liste ) => {
					if ( passt && liste.value && eintrag.getAttribute( 'data-' + liste.dataset.filter ) !== liste.value ) {
						passt = false;
					}
				} );
				eintrag.hidden = ! passt;
				sichtbar += passt ? 1 : 0;
			} );
			if ( leer ) {
				leer.hidden = sichtbar > 0;
			}
		}

		if ( suche ) {
			suche.addEventListener( 'input', filtern );
		}
		auswahl.forEach( ( liste ) => liste.addEventListener( 'change', filtern ) );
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
