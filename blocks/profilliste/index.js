/**
 * Editor für den Block „Entra-Profilliste“ (ohne Build-Schritt, daher ohne JSX).
 *
 * Der Block ist dynamisch (render.php) und speichert nur Attribute. Die Vorschau im Editor rendert der Server
 * (ServerSideRender), Suche, Auswahl und Seiten für Besucher funktionieren erst im Frontend (view.js). Die Auswahlwerte für die
 * festen Filter kommen aus der REST-Route hbaes-azuresync/v1/filterwerte (nur mit edit_posts).
 *
 * @package HbaesAzureSync
 */

( function ( blocks, element, blockEditor, components, data, i18n, apiFetch, serverSideRender ) {
	'use strict';

	const el = element.createElement;
	const __ = i18n.__;
	const { InspectorControls, useBlockProps } = blockEditor;
	const { PanelBody, SelectControl, CheckboxControl, ToggleControl, RangeControl, TextControl, FormTokenField, Disabled } = components;
	const ServerSideRender = serverSideRender;

	const FELDER = [
		{ value: 'foto', label: __( 'Foto', 'hbaes-azuresync' ) },
		{ value: 'name', label: __( 'Name', 'hbaes-azuresync' ) },
		{ value: 'position', label: __( 'Position', 'hbaes-azuresync' ) },
		{ value: 'abteilung', label: __( 'Abteilung', 'hbaes-azuresync' ) },
		{ value: 'telefon', label: __( 'Telefon', 'hbaes-azuresync' ) },
		{ value: 'mobiltelefon', label: __( 'Mobiltelefon', 'hbaes-azuresync' ) },
		{ value: 'email', label: __( 'E-Mail', 'hbaes-azuresync' ) },
		{ value: 'adresse', label: __( 'Adresse', 'hbaes-azuresync' ) },
		{ value: 'manager', label: __( 'Manager', 'hbaes-azuresync' ) },
	];

	const AUSWAHL = [
		{ value: 'abteilung', label: __( 'Abteilung', 'hbaes-azuresync' ) },
		{ value: 'ort', label: __( 'Ort', 'hbaes-azuresync' ) },
		{ value: 'position', label: __( 'Position', 'hbaes-azuresync' ) },
	];

	// Filterwerte, einmal je Editor-Sitzung geladen.
	let filterAnfrage = null;

	/**
	 * Lädt die Werte für die festen Filter.
	 *
	 * @return {Object|null} abteilungen, orte, positionen, rollen, gruppen oder null, solange sie laden.
	 */
	function useFilterwerte() {
		const [ werte, setWerte ] = element.useState( null );
		element.useEffect( () => {
			let aktiv = true;
			if ( ! filterAnfrage ) {
				filterAnfrage = apiFetch( { path: '/hbaes-azuresync/v1/filterwerte' } ).catch( () => ( {
					abteilungen: [],
					orte: [],
					positionen: [],
					rollen: [],
					gruppen: [],
				} ) );
			}
			filterAnfrage.then( ( antwort ) => {
				if ( aktiv ) {
					setWerte( antwort );
				}
			} );
			return () => {
				aktiv = false;
			};
		}, [] );
		return werte;
	}

	/**
	 * Fügt einen Wert in eine Liste ein bzw. entfernt ihn, Reihenfolge wie in der Vorlage.
	 *
	 * @param {string[]} liste   Aktuelle Werte.
	 * @param {string}   wert    Wert.
	 * @param {boolean}  an      Einfügen (true) oder entfernen.
	 * @param {Object[]} vorlage Reihenfolge (value).
	 * @return {string[]} Neue Liste.
	 */
	function umschalten( liste, wert, an, vorlage ) {
		const neu = an ? liste.concat( [ wert ] ) : liste.filter( ( w ) => w !== wert );
		return vorlage.map( ( v ) => v.value ).filter( ( v ) => neu.indexOf( v ) !== -1 );
	}

	function ListeEdit( props ) {
		const { attributes: a, setAttributes } = props;
		const werte = useFilterwerte();
		const seiten = data.useSelect(
			( select ) =>
				select( 'core' ).getEntityRecords( 'postType', 'page', {
					per_page: 100,
					status: 'publish',
					orderby: 'title',
					order: 'asc',
					_fields: 'id,title',
				} ) || [],
			[]
		);
		const blockProps = useBlockProps();
		const neu40 = { __next40pxDefaultSize: true, __nextHasNoMarginBottom: true };

		const darstellung = el(
			PanelBody,
			{ title: __( 'Darstellung', 'hbaes-azuresync' ) },
			el( SelectControl, {
				label: __( 'Darstellung', 'hbaes-azuresync' ),
				value: a.darstellung,
				options: [
					{ value: 'tabelle', label: __( 'Tabelle', 'hbaes-azuresync' ) },
					{ value: 'karten', label: __( 'Karten', 'hbaes-azuresync' ) },
				],
				onChange: ( wert ) => setAttributes( { darstellung: wert } ),
				...neu40,
			} ),
			el( 'p', { className: 'components-base-control__label' }, __( 'Angaben', 'hbaes-azuresync' ) ),
			FELDER.map( ( f ) =>
				el( CheckboxControl, {
					key: f.value,
					label: f.label,
					checked: a.spalten.indexOf( f.value ) !== -1,
					onChange: ( an ) => setAttributes( { spalten: umschalten( a.spalten, f.value, an, FELDER ) } ),
					__nextHasNoMarginBottom: true,
				} )
			),
			a.spalten.indexOf( 'foto' ) !== -1
				? el( RangeControl, {
						label: __( 'Fotogröße (Pixel)', 'hbaes-azuresync' ),
						min: 16,
						max: 256,
						value: a.fotoGroesse,
						onChange: ( wert ) => setAttributes( { fotoGroesse: wert || 48 } ),
						...neu40,
				  } )
				: null,
			a.spalten.indexOf( 'abteilung' ) !== -1
				? el( ToggleControl, {
						label: __( 'Mehrere Abteilungen als Liste', 'hbaes-azuresync' ),
						help: __( 'Untereinander als Aufzählung statt mit Komma getrennt.', 'hbaes-azuresync' ),
						checked: a.abteilungAlsListe,
						onChange: ( wert ) => setAttributes( { abteilungAlsListe: wert } ),
						__nextHasNoMarginBottom: true,
				  } )
				: null,
			el( ToggleControl, {
				label: __( 'Telefon und E-Mail als Link (tel:, mailto:)', 'hbaes-azuresync' ),
				checked: a.verlinken,
				onChange: ( wert ) => setAttributes( { verlinken: wert } ),
				__nextHasNoMarginBottom: true,
			} )
		);

		const filter = el(
			PanelBody,
			{ title: __( 'Feste Filter und Sortierung', 'hbaes-azuresync' ), initialOpen: false },
			el( FormTokenField, {
				label: __( 'Abteilungen', 'hbaes-azuresync' ),
				value: a.abteilungen,
				suggestions: werte ? werte.abteilungen : [],
				onChange: ( wert ) => setAttributes( { abteilungen: wert } ),
				__experimentalExpandOnFocus: true,
				...neu40,
			} ),
			el( FormTokenField, {
				label: __( 'Orte', 'hbaes-azuresync' ),
				value: a.orte,
				suggestions: werte ? werte.orte : [],
				onChange: ( wert ) => setAttributes( { orte: wert } ),
				__experimentalExpandOnFocus: true,
				...neu40,
			} ),
			el( SelectControl, {
				label: __( 'WordPress-Rolle', 'hbaes-azuresync' ),
				value: a.rolle,
				options: [ { value: '', label: __( 'Alle', 'hbaes-azuresync' ) } ].concat( werte ? werte.rollen : [] ),
				onChange: ( wert ) => setAttributes( { rolle: wert } ),
				...neu40,
			} ),
			el( SelectControl, {
				label: __( 'Entra-Gruppe', 'hbaes-azuresync' ),
				help: __( 'Nur Mitglieder dieser Gruppe (Azure-Rolle, braucht „Gruppen als Rollen“).', 'hbaes-azuresync' ),
				value: a.gruppe,
				options: [ { value: '', label: __( 'Alle', 'hbaes-azuresync' ) } ].concat( werte ? werte.gruppen : [] ),
				onChange: ( wert ) => setAttributes( { gruppe: wert } ),
				...neu40,
			} ),
			el( SelectControl, {
				label: __( 'Sortierung', 'hbaes-azuresync' ),
				value: a.sortierung,
				options: [
					{ value: 'nachname', label: __( 'Nachname', 'hbaes-azuresync' ) },
					{ value: 'name', label: __( 'Anzeigename', 'hbaes-azuresync' ) },
					{ value: 'abteilung', label: __( 'Abteilung', 'hbaes-azuresync' ) },
					{ value: 'position', label: __( 'Position', 'hbaes-azuresync' ) },
					{ value: 'ort', label: __( 'Ort', 'hbaes-azuresync' ) },
				],
				onChange: ( wert ) => setAttributes( { sortierung: wert } ),
				...neu40,
			} ),
			el( RangeControl, {
				label: __( 'Höchstens (0 = alle)', 'hbaes-azuresync' ),
				min: 0,
				max: 200,
				value: a.anzahl,
				onChange: ( wert ) => setAttributes( { anzahl: wert || 0 } ),
				...neu40,
			} ),
			el( RangeControl, {
				label: __( 'Einträge je Seite (0 = alle auf einer Seite)', 'hbaes-azuresync' ),
				help: __( 'Mit Seiten zeigt die Liste Links zum Blättern. Ohne Seiten höchstens 1000 Einträge.', 'hbaes-azuresync' ),
				min: 0,
				max: 100,
				value: a.proSeite,
				onChange: ( wert ) => setAttributes( { proSeite: wert || 0 } ),
				...neu40,
			} )
		);

		const besucher = el(
			PanelBody,
			{ title: __( 'Filter für Besucher', 'hbaes-azuresync' ), initialOpen: false },
			el( ToggleControl, {
				label: __( 'Suchfeld anzeigen', 'hbaes-azuresync' ),
				help: __( 'Sucht in Name, Position, Abteilung und Ort, ohne die Seite neu zu laden.', 'hbaes-azuresync' ),
				checked: a.suche,
				onChange: ( wert ) => setAttributes( { suche: wert } ),
				__nextHasNoMarginBottom: true,
			} ),
			el( 'p', { className: 'components-base-control__label' }, __( 'Auswahllisten', 'hbaes-azuresync' ) ),
			AUSWAHL.map( ( f ) =>
				el( CheckboxControl, {
					key: f.value,
					label: f.label,
					checked: a.auswahl.indexOf( f.value ) !== -1,
					onChange: ( an ) => setAttributes( { auswahl: umschalten( a.auswahl, f.value, an, AUSWAHL ) } ),
					__nextHasNoMarginBottom: true,
				} )
			)
		);

		const detail = el(
			PanelBody,
			{ title: __( 'Detailseite und Sichtbarkeit', 'hbaes-azuresync' ), initialOpen: false },
			el( SelectControl, {
				label: __( 'Detailseite', 'hbaes-azuresync' ),
				help: __( 'Seite mit einem Block „Entra-Profil“, bei dem „Benutzer aus der Adresse“ an ist. Der Button öffnet sie mit ?profil=<ID>.', 'hbaes-azuresync' ),
				value: String( a.detailseite ),
				options: [ { value: '0', label: __( 'Keine (kein Button)', 'hbaes-azuresync' ) } ].concat(
					seiten.map( ( s ) => ( { value: String( s.id ), label: ( s.title && s.title.rendered ) || '#' + s.id } ) )
				),
				onChange: ( wert ) => setAttributes( { detailseite: parseInt( wert, 10 ) || 0 } ),
				...neu40,
			} ),
			a.detailseite
				? el( TextControl, {
						label: __( 'Text des Buttons', 'hbaes-azuresync' ),
						placeholder: __( 'Details', 'hbaes-azuresync' ),
						value: a.detailText,
						onChange: ( wert ) => setAttributes( { detailText: wert } ),
						...neu40,
				  } )
				: null,
			el( SelectControl, {
				label: __( 'Sichtbar für', 'hbaes-azuresync' ),
				value: a.sichtbarkeit,
				options: [
					{ value: 'alle', label: __( 'Alle Besucher', 'hbaes-azuresync' ) },
					{ value: 'angemeldet', label: __( 'Nur angemeldete Besucher', 'hbaes-azuresync' ) },
				],
				onChange: ( wert ) => setAttributes( { sichtbarkeit: wert } ),
				...neu40,
			} )
		);

		return el(
			'div',
			blockProps,
			el( InspectorControls, null, darstellung, filter, besucher, detail ),
			el( Disabled, null, el( ServerSideRender, { block: 'hbaes-azuresync/profilliste', attributes: a } ) )
		);
	}

	blocks.registerBlockType( 'hbaes-azuresync/profilliste', {
		edit: ListeEdit,
		save: () => null,
	} );
} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.data,
	window.wp.i18n,
	window.wp.apiFetch,
	window.wp.serverSideRender
);
