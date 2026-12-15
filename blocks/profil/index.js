/**
 * Editor für die Blöcke „Entra-Profil“ und „Entra-Profilfeld“ (ohne Build-Schritt, daher ohne JSX).
 *
 * Beide Blöcke sind dynamisch (render.php). Der Elternblock speichert nur die Unterblöcke, die Unterblöcke speichern
 * nichts. Jedes Feld erscheint als eigene Variation im Block-Inserter.
 *
 * @package HbaesAzureSync
 */

( function ( blocks, element, blockEditor, components, data, i18n ) {
	'use strict';

	const el = element.createElement;
	const __ = i18n.__;
	const { InnerBlocks, InspectorControls, useBlockProps, useInnerBlocksProps } = blockEditor;
	const { PanelBody, ComboboxControl, ToggleControl, RangeControl } = components;

	const FELDER = [
		{ name: 'name', title: __( 'Name', 'hbaes-azuresync' ), icon: 'admin-users' },
		{ name: 'foto', title: __( 'Foto', 'hbaes-azuresync' ), icon: 'format-image' },
		{ name: 'position', title: __( 'Position', 'hbaes-azuresync' ), icon: 'businessman' },
		{ name: 'abteilung', title: __( 'Abteilung', 'hbaes-azuresync' ), icon: 'groups' },
		{ name: 'telefon', title: __( 'Telefon', 'hbaes-azuresync' ), icon: 'phone' },
		{ name: 'mobiltelefon', title: __( 'Mobiltelefon', 'hbaes-azuresync' ), icon: 'smartphone' },
		{ name: 'adresse', title: __( 'Adresse', 'hbaes-azuresync' ), icon: 'location' },
		{ name: 'manager', title: __( 'Manager', 'hbaes-azuresync' ), icon: 'networking' },
	];

	const titel = ( feld ) => ( FELDER.find( ( f ) => f.name === feld ) || FELDER[ 0 ] ).title;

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
		const { attributes, setAttributes } = props;
		const feld = attributes.feld;
		const t = titel( feld );
		const blockProps = useBlockProps( { className: 'hbaes-azuresync-feld-' + feld } );

		const inhalt =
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
						el( 'em', null, '[' + t + ']' )
				  );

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
		if ( 'telefon' === feld || 'mobiltelefon' === feld ) {
			einstellungen.push(
				el( ToggleControl, {
					key: 'verlinken',
					label: __( 'Als Telefon-Link (tel:)', 'hbaes-azuresync' ),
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
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.data, window.wp.i18n );
