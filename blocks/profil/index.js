/**
 * Editor für die Blöcke „Entra-Profil“ und „Entra-Profilfeld“ (ohne Build-Schritt, daher ohne JSX).
 *
 * Beide Blöcke sind dynamisch (render.php). Der Elternblock speichert nur die Unterblöcke, die Unterblöcke speichern
 * nichts. Jedes Feld erscheint als eigene Variation im Block-Inserter. Im Editor zeigen die Unterblöcke die echten
 * Werte (REST-Route hbaes-azuresync/v1/profil, nur mit edit_posts), solange sie laden einen Platzhalter.
 *
 * @package HbaesAzureSync
 */

( function ( blocks, element, blockEditor, components, data, i18n, apiFetch, url ) {
	'use strict';

	const el = element.createElement;
	const __ = i18n.__;
	const { InnerBlocks, InspectorControls, useBlockProps, useInnerBlocksProps } = blockEditor;
	const { PanelBody, ComboboxControl, ToggleControl, RangeControl, SelectControl } = components;

	const FELDER = [
		{ name: 'name', title: __( 'Name', 'hbaes-azuresync' ), icon: 'admin-users' },
		{ name: 'foto', title: __( 'Foto', 'hbaes-azuresync' ), icon: 'format-image' },
		{ name: 'position', title: __( 'Position', 'hbaes-azuresync' ), icon: 'businessman' },
		{ name: 'abteilung', title: __( 'Abteilung', 'hbaes-azuresync' ), icon: 'groups' },
		{ name: 'telefon', title: __( 'Telefon', 'hbaes-azuresync' ), icon: 'phone' },
		{ name: 'mobiltelefon', title: __( 'Mobiltelefon', 'hbaes-azuresync' ), icon: 'smartphone' },
		{ name: 'email', title: __( 'E-Mail', 'hbaes-azuresync' ), icon: 'email' },
		{ name: 'adresse', title: __( 'Adresse', 'hbaes-azuresync' ), icon: 'location' },
		{ name: 'manager', title: __( 'Manager', 'hbaes-azuresync' ), icon: 'networking' },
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
					path: url.addQueryArgs( '/hbaes-azuresync/v1/profil', { benutzer, beitrag: benutzer ? 0 : beitrag } ),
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

		const blockProps = useBlockProps( { className: 'hbaes-azuresync-profil' } );
		const innerBlocksProps = useInnerBlocksProps( blockProps, {
			allowedBlocks: [ 'hbaes-azuresync/profilfeld' ],
			template: [
				[ 'hbaes-azuresync/profilfeld', { feld: 'foto' } ],
				[ 'hbaes-azuresync/profilfeld', { feld: 'name' } ],
				[ 'hbaes-azuresync/profilfeld', { feld: 'position' } ],
				[ 'hbaes-azuresync/profilfeld', { feld: 'telefon', beschriftung: true } ],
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
					{ title: __( 'Benutzer', 'hbaes-azuresync' ) },
					el( ComboboxControl, {
						label: __( 'Profil von', 'hbaes-azuresync' ),
						help: __( 'Leer = Autor des Beitrags. Deaktivierte Benutzer werden nie angezeigt.', 'hbaes-azuresync' ),
						value: attributes.benutzerId ? String( attributes.benutzerId ) : null,
						options: optionen,
						onChange: ( wert ) => setAttributes( { benutzerId: wert ? parseInt( wert, 10 ) : 0 } ),
						onFilterValueChange: setSuche,
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					} ),
					el( ToggleControl, {
						label: __( 'Benutzer aus der Adresse (?profil=)', 'hbaes-azuresync' ),
						help: __( 'Für die Detailseite der Entra-Profilliste: zeigt den Benutzer, dessen Details-Button geklickt wurde. Ohne Parameter gilt die Auswahl oben.', 'hbaes-azuresync' ),
						checked: attributes.ausAdresse,
						onChange: ( wert ) => setAttributes( { ausAdresse: wert } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( SelectControl, {
						label: __( 'Sichtbar für', 'hbaes-azuresync' ),
						value: attributes.sichtbarkeit,
						options: [
							{ value: 'alle', label: __( 'Alle Besucher', 'hbaes-azuresync' ) },
							{ value: 'angemeldet', label: __( 'Nur angemeldete Besucher', 'hbaes-azuresync' ) },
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
		const blockProps = useBlockProps( { className: 'hbaes-azuresync-feld-' + feld } );

		// Ohne gewählten Benutzer gilt der Autor. Im gerade bearbeiteten Beitrag der (auch ungespeicherte) Autor aus dem
		// Editor, sonst (z. B. in einer Abfrageschleife) der Autor des Beitrags aus dem Kontext.
		const gewaehlt = context[ 'hbaes-azuresync/benutzerId' ] || 0;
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
			'[' + t + ']' + ( werte ? ' – ' + ( werte.gefunden ? __( 'leer', 'hbaes-azuresync' ) : __( 'kein Benutzer', 'hbaes-azuresync' ) ) : '' )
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
						attributes.beschriftung ? el( 'span', { className: 'hbaes-azuresync-beschriftung' }, t + ': ' ) : null,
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
					? '<ul class="hbaes-azuresync-abteilungen"><li>' + teile.join( '</li><li>' ) + '</li></ul>'
					: html;
			inhalt = el(
				element.Fragment,
				null,
				attributes.beschriftung ? el( 'span', { className: 'hbaes-azuresync-beschriftung' }, t + ': ' ) : null,
				el( element.RawHTML, null, ausgabe )
			);
		}

		const einstellungen = [];
		if ( 'foto' === feld ) {
			einstellungen.push(
				el( RangeControl, {
					key: 'groesse',
					label: __( 'Größe (Pixel)', 'hbaes-azuresync' ),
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
					label: __( 'Beschriftung anzeigen', 'hbaes-azuresync' ),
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
					label: __( 'Mehrere Abteilungen als Liste', 'hbaes-azuresync' ),
					help: __( 'Untereinander als Aufzählung statt mit Komma getrennt.', 'hbaes-azuresync' ),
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
					label: 'email' === feld ? __( 'Als E-Mail-Link (mailto:)', 'hbaes-azuresync' ) : __( 'Als Telefon-Link (tel:)', 'hbaes-azuresync' ),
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

	blocks.registerBlockType( 'hbaes-azuresync/profilfeld', {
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

	blocks.registerBlockType( 'hbaes-azuresync/profil', {
		edit: ProfilEdit,
		save: () => el( InnerBlocks.Content ),
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.data, window.wp.i18n, window.wp.apiFetch, window.wp.url );
