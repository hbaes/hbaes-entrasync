/**
 * Editor für die Blöcke „Entra-Profil“ und „Entra-Profilfeld“ (ohne Build-Schritt, daher ohne JSX).
 *
 * Beide Blöcke sind dynamisch (render.php). Der Elternblock speichert nur die Unterblöcke, die Unterblöcke speichern
 * nichts. Jedes Feld erscheint als eigene Variation im Block-Inserter. Im Editor zeigen die Unterblöcke die echten
 * Werte (REST-Route hbaes-entrasync/v1/profil, nur mit edit_posts), solange sie laden einen Platzhalter.
 *
 * @package HbaesEntraSync
 */

( function ( blocks, element, blockEditor, components, data, i18n, apiFetch, url ) {
	'use strict';

	const el = element.createElement;
	const __ = i18n.__;
	const { InnerBlocks, InspectorControls, useBlockProps, useInnerBlocksProps } = blockEditor;
	const { PanelBody, ComboboxControl, ToggleControl, RangeControl, SelectControl } = components;

	const FELDER = [
		{ name: 'name', title: __( 'Name', 'hbaes-entrasync' ), icon: 'admin-users' },
		{ name: 'foto', title: __( 'Foto', 'hbaes-entrasync' ), icon: 'format-image' },
		{ name: 'position', title: __( 'Position', 'hbaes-entrasync' ), icon: 'businessman' },
		{ name: 'abteilung', title: __( 'Abteilung', 'hbaes-entrasync' ), icon: 'groups' },
		{ name: 'telefon', title: __( 'Telefon', 'hbaes-entrasync' ), icon: 'phone' },
		{ name: 'mobiltelefon', title: __( 'Mobiltelefon', 'hbaes-entrasync' ), icon: 'smartphone' },
		{ name: 'email', title: __( 'E-Mail', 'hbaes-entrasync' ), icon: 'email' },
		{ name: 'adresse', title: __( 'Adresse', 'hbaes-entrasync' ), icon: 'location' },
		{ name: 'manager', title: __( 'Manager', 'hbaes-entrasync' ), icon: 'networking' },
	];

	const titel = ( feld ) => ( FELDER.find( ( f ) => f.name === feld ) || FELDER[ 0 ] ).title;

	// Vorschauwerte je Benutzer bzw. Beitrag, einmal je Editor-Sitzung geladen.
	const cache = {};

	/**
	 * Lädt die Vorschauwerte (gefunden, felder, foto) über die REST-Route.
	 *
	 * @param {number} benutzer Benutzer-ID (0 = Autor des Beitrags).
	 * @param {number} beitrag  Beitrags-ID für den Autor.
	 * @return {Object|null} Werte oder null, solange sie laden bzw. bei Fehlern.
	 */
	function useVorschau( benutzer, beitrag ) {
		const schluessel = benutzer + '-' + ( benutzer ? 0 : beitrag );
		const [ werte, setWerte ] = element.useState( cache[ schluessel ] ? cache[ schluessel ].werte : null );
		element.useEffect( () => {
			let aktiv = true;
			if ( ! cache[ schluessel ] ) {
				const eintrag = { werte: null };
				eintrag.anfrage = apiFetch( {
					path: url.addQueryArgs( '/hbaes-entrasync/v1/profil', { benutzer, beitrag: benutzer ? 0 : beitrag } ),
				} )
					.then( ( antwort ) => {
						eintrag.werte = antwort;
						return antwort;
					} )
					.catch( () => null );
				cache[ schluessel ] = eintrag;
			}
			cache[ schluessel ].anfrage.then( ( antwort ) => {
				if ( aktiv ) {
					setWerte( antwort );
				}
			} );
			return () => {
				aktiv = false;
			};
		}, [ schluessel ] );
		return werte;
	}

	/**
	 * Elternblock: Benutzer wählen, Unterblöcke anordnen.
	 *
	 * @param {Object} props Block-Props.
	 * @return {Element} Editor-Ansicht.
	 */
	function ProfilEdit( props ) {
		const { attributes, setAttributes } = props;
		const [ suche, setSuche ] = element.useState( '' );

		const { treffer, gewaehlt } = data.useSelect(
			( select ) => {
				const core = select( 'core' );
				const abfrage = { per_page: 20, context: 'view', _fields: 'id,name' };
				if ( suche ) {
					abfrage.search = suche;
				}
				return {
					treffer: core.getEntityRecords( 'root', 'user', abfrage ) || [],
					gewaehlt: attributes.benutzerId
						? core.getEntityRecord( 'root', 'user', attributes.benutzerId, { context: 'view', _fields: 'id,name' } )
						: null,
				};
			},
			[ suche, attributes.benutzerId ]
		);

		const optionen = treffer.map( ( b ) => ( { value: String( b.id ), label: b.name } ) );
		if ( gewaehlt && ! optionen.some( ( o ) => o.value === String( gewaehlt.id ) ) ) {
			optionen.unshift( { value: String( gewaehlt.id ), label: gewaehlt.name } );
		}

		const blockProps = useBlockProps( { className: 'hbaes-entrasync-profil' } );
		const innerBlocksProps = useInnerBlocksProps( blockProps, {
			allowedBlocks: [ 'hbaes-entrasync/profilfeld' ],
			template: [
				[ 'hbaes-entrasync/profilfeld', { feld: 'foto' } ],
				[ 'hbaes-entrasync/profilfeld', { feld: 'name' } ],
				[ 'hbaes-entrasync/profilfeld', { feld: 'position' } ],
				[ 'hbaes-entrasync/profilfeld', { feld: 'telefon', beschriftung: true } ],
			],
		} );

		return el(
			element.Fragment,
			null,
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Benutzer', 'hbaes-entrasync' ) },
					el( ComboboxControl, {
						label: __( 'Profil von', 'hbaes-entrasync' ),
						help: __( 'Leer = Autor des Beitrags. Deaktivierte Benutzer werden nie angezeigt.', 'hbaes-entrasync' ),
						value: attributes.benutzerId ? String( attributes.benutzerId ) : null,
						options: optionen,
						onChange: ( wert ) => setAttributes( { benutzerId: wert ? parseInt( wert, 10 ) : 0 } ),
						onFilterValueChange: setSuche,
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					} ),
					el( ToggleControl, {
						label: __( 'Benutzer aus der Adresse (?profil=)', 'hbaes-entrasync' ),
						help: __( 'Für die Detailseite der Entra-Profilliste: zeigt den Benutzer, dessen Details-Button geklickt wurde. Ohne Parameter gilt die Auswahl oben.', 'hbaes-entrasync' ),
						checked: attributes.ausAdresse,
						onChange: ( wert ) => setAttributes( { ausAdresse: wert } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( SelectControl, {
						label: __( 'Sichtbar für', 'hbaes-entrasync' ),
						value: attributes.sichtbarkeit,
						options: [
							{ value: 'alle', label: __( 'Alle Besucher', 'hbaes-entrasync' ) },
							{ value: 'angemeldet', label: __( 'Nur angemeldete Besucher', 'hbaes-entrasync' ) },
						],
						onChange: ( wert ) => setAttributes( { sichtbarkeit: wert } ),
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					} )
				)
			),
			el( 'div', innerBlocksProps )
		);
	}

	/**
	 * Unterblock: Platzhalter im Editor, die Werte kommen erst beim Ausgeben aus dem Profil.
	 *
	 * @param {Object} props Block-Props.
	 * @return {Element} Editor-Ansicht.
	 */
	function FeldEdit( props ) {
		const { attributes, setAttributes, context } = props;
		const feld = attributes.feld;
		const t = titel( feld );
		const blockProps = useBlockProps( { className: 'hbaes-entrasync-feld-' + feld } );

		// Ohne gewählten Benutzer gilt der Autor. Im gerade bearbeiteten Beitrag der (auch ungespeicherte) Autor aus dem
		// Editor, sonst (z. B. in einer Abfrageschleife) der Autor des Beitrags aus dem Kontext.
		const gewaehlt = context[ 'hbaes-entrasync/benutzerId' ] || 0;
		const beitrag = context.postId || 0;
		const autor = data.useSelect(
			( select ) => {
				const editor = select( 'core/editor' );
				if ( gewaehlt || ! editor || ! editor.getCurrentPostId || editor.getCurrentPostId() !== beitrag ) {
					return 0;
				}
				return editor.getEditedPostAttribute( 'author' ) || 0;
			},
			[ gewaehlt, beitrag ]
		);
		const werte = useVorschau( gewaehlt || autor, beitrag );
		const html = werte && werte.gefunden ? werte.felder[ feld ] || '' : '';
		const leer = el(
			'em',
			{ style: { opacity: 0.6 } },
			'[' + t + ']' + ( werte ? ' – ' + ( werte.gefunden ? __( 'leer', 'hbaes-entrasync' ) : __( 'kein Benutzer', 'hbaes-entrasync' ) ) : '' )
		);

		const platzhalter =
			'foto' === feld
				? el(
						'span',
						{
							style: {
								display: 'inline-flex',
								alignItems: 'center',
								justifyContent: 'center',
								width: attributes.groesse + 'px',
								height: attributes.groesse + 'px',
								borderRadius: '50%',
								background: '#dcdcde',
								fontSize: '12px',
							},
						},
						t
				  )
				: el(
						element.Fragment,
						null,
						attributes.beschriftung ? el( 'span', { className: 'hbaes-entrasync-beschriftung' }, t + ': ' ) : null,
						leer
				  );

		let inhalt = platzhalter;
		if ( 'foto' === feld && werte && werte.gefunden && werte.foto ) {
			inhalt = el( 'img', {
				src: werte.foto,
				alt: '',
				width: attributes.groesse,
				height: attributes.groesse,
				style: { borderRadius: '50%', objectFit: 'cover' },
			} );
		} else if ( 'foto' !== feld && '' !== html ) {
			// Die Vorschau liefert Abteilungen mit „, “ verbunden (Teile schon escaped), als Liste wie im Frontend.
			const teile = html.split( ', ' );
			const ausgabe =
				'abteilung' === feld && attributes.alsListe && teile.length > 1
					? '<ul class="hbaes-entrasync-abteilungen"><li>' + teile.join( '</li><li>' ) + '</li></ul>'
					: html;
			inhalt = el(
				element.Fragment,
				null,
				attributes.beschriftung ? el( 'span', { className: 'hbaes-entrasync-beschriftung' }, t + ': ' ) : null,
				el( element.RawHTML, null, ausgabe )
			);
		}

		const einstellungen = [];
		if ( 'foto' === feld ) {
			einstellungen.push(
				el( RangeControl, {
					key: 'groesse',
					label: __( 'Größe (Pixel)', 'hbaes-entrasync' ),
					min: 32,
					max: 256,
					value: attributes.groesse,
					onChange: ( wert ) => setAttributes( { groesse: wert || 96 } ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			);
		} else {
			einstellungen.push(
				el( ToggleControl, {
					key: 'beschriftung',
					label: __( 'Beschriftung anzeigen', 'hbaes-entrasync' ),
					checked: attributes.beschriftung,
					onChange: ( wert ) => setAttributes( { beschriftung: wert } ),
					__nextHasNoMarginBottom: true,
				} )
			);
		}
		if ( 'abteilung' === feld ) {
			einstellungen.push(
				el( ToggleControl, {
					key: 'alsListe',
					label: __( 'Mehrere Abteilungen als Liste', 'hbaes-entrasync' ),
					help: __( 'Untereinander als Aufzählung statt mit Komma getrennt.', 'hbaes-entrasync' ),
					checked: attributes.alsListe,
					onChange: ( wert ) => setAttributes( { alsListe: wert } ),
					__nextHasNoMarginBottom: true,
				} )
			);
		}
		if ( 'telefon' === feld || 'mobiltelefon' === feld || 'email' === feld ) {
			einstellungen.push(
				el( ToggleControl, {
					key: 'verlinken',
					label: 'email' === feld ? __( 'Als E-Mail-Link (mailto:)', 'hbaes-entrasync' ) : __( 'Als Telefon-Link (tel:)', 'hbaes-entrasync' ),
					checked: attributes.verlinken,
					onChange: ( wert ) => setAttributes( { verlinken: wert } ),
					__nextHasNoMarginBottom: true,
				} )
			);
		}

		return el(
			element.Fragment,
			null,
			el( InspectorControls, null, el( PanelBody, { title: t }, einstellungen ) ),
			el( 'div', blockProps, inhalt )
		);
	}

	blocks.registerBlockType( 'hbaes-entrasync/profilfeld', {
		edit: FeldEdit,
		save: () => null,
		__experimentalLabel: ( attrs ) => titel( attrs.feld ),
		variations: FELDER.map( ( f ) => ( {
			name: f.name,
			title: f.title,
			icon: f.icon,
			attributes: { feld: f.name },
			isActive: [ 'feld' ],
			scope: [ 'inserter', 'transform', 'block' ],
		} ) ),
	} );

	blocks.registerBlockType( 'hbaes-entrasync/profil', {
		edit: ProfilEdit,
		save: () => el( InnerBlocks.Content ),
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.data, window.wp.i18n, window.wp.apiFetch, window.wp.url );
