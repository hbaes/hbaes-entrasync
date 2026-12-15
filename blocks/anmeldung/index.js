/**
 * Editor für den Block „Entra-Anmeldung“ (ohne Build-Schritt, daher ohne JSX).
 *
 * Der Block ist dynamisch (render.php) und speichert nur Attribute. Die Vorschau rendert der Server (ServerSideRender)
 * und zeigt dabei die Ansicht für Besucher, auch wenn der Redakteur angemeldet ist.
 *
 * @package HbaesAzureSync
 */

( function ( blocks, element, blockEditor, components, i18n, serverSideRender ) {
	'use strict';

	const el = element.createElement;
	const __ = i18n.__;
	const { InspectorControls, useBlockProps } = blockEditor;
	const { PanelBody, SelectControl, ToggleControl, TextControl, Disabled } = components;

	blocks.registerBlockType( 'hbaes-azuresync/anmeldung', {
		edit( props ) {
			const { attributes: a, setAttributes } = props;
			const blockProps = useBlockProps();

			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Anmeldung', 'hbaes-azuresync' ) },
						el( SelectControl, {
							label: __( 'Benutzername und Passwort', 'hbaes-azuresync' ),
							value: a.passwort,
							options: [
								{ value: 'aufklappbar', label: __( 'Aufklappbar unter dem Microsoft-Button', 'hbaes-azuresync' ) },
								{ value: 'immer', label: __( 'Immer sichtbar', 'hbaes-azuresync' ) },
								{ value: 'nie', label: __( 'Nicht anzeigen (nur Microsoft)', 'hbaes-azuresync' ) },
							],
							help: __( 'Ist die Anmeldung mit Microsoft ausgeschaltet, zeigt der Block immer Benutzername und Passwort.', 'hbaes-azuresync' ),
							onChange: ( wert ) => setAttributes( { passwort: wert } ),
						} ),
						'nie' !== a.passwort &&
							el( ToggleControl, {
								label: __( '„Angemeldet bleiben“ anbieten', 'hbaes-azuresync' ),
								checked: a.merken,
								onChange: ( wert ) => setAttributes( { merken: wert } ),
							} ),
						el( TextControl, {
							label: __( 'Ziel nach der Anmeldung', 'hbaes-azuresync' ),
							value: a.ziel,
							placeholder: __( 'aktuelle Seite', 'hbaes-azuresync' ),
							help: __( 'Adresse auf dieser Website, leer = die Seite mit dem Block.', 'hbaes-azuresync' ),
							onChange: ( wert ) => setAttributes( { ziel: wert } ),
						} ),
						el( SelectControl, {
							label: __( 'Für Angemeldete', 'hbaes-azuresync' ),
							value: a.angemeldet,
							options: [
								{ value: 'abmelden', label: __( 'Name und Link „Abmelden“ zeigen', 'hbaes-azuresync' ) },
								{ value: 'nichts', label: __( 'Nichts anzeigen', 'hbaes-azuresync' ) },
							],
							onChange: ( wert ) => setAttributes( { angemeldet: wert } ),
						} )
					)
				),
				el( Disabled, null, el( serverSideRender, { block: 'hbaes-azuresync/anmeldung', attributes: a } ) )
			);
		},
		save() {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n, window.wp.serverSideRender );
