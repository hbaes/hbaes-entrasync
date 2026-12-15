<?php
/**
 * Block „Entra-Anmeldung“ und Blockkategorie „Azure-Sync“.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Anmeldeblock;
use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Sso;

require __DIR__ . '/bootstrap.php';

/**
 * Rendert den Block wie WordPress (mit Wrapper-Attributen).
 *
 * @param array<string, mixed> $attribute Attribute.
 * @return string
 */
function az_anmeldung( array $attribute = array() ): string {
	return render_block(
		array(
			'blockName'    => 'hbaes-azuresync/anmeldung',
			'attrs'        => $attribute,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		)
	);
}

// Kategorie und Registrierung.
$typ = WP_Block_Type_Registry::get_instance()->get_registered( 'hbaes-azuresync/anmeldung' );
az_pruefen( null !== $typ, 'Block registriert' );
$kategorien = apply_filters( 'block_categories_all', array(), null );
az_pruefen( in_array( Plugin::BLOCKKATEGORIE, array_column( $kategorien, 'slug' ), true ), 'Blockkategorie „Azure-Sync“ registriert' );
az_pruefen( 1 === count( array_keys( array_column( Plugin::blockkategorie( $kategorien ), 'slug' ), Plugin::BLOCKKATEGORIE, true ) ), 'Kategorie nicht doppelt' );
$falsch = array();
foreach ( array( 'profil', 'profilfeld', 'profilliste', 'anmeldung' ) as $name ) {
	$block = WP_Block_Type_Registry::get_instance()->get_registered( 'hbaes-azuresync/' . $name );
	if ( ! $block || Plugin::BLOCKKATEGORIE !== $block->category ) {
		$falsch[] = $name;
	}
}
az_pruefen( array() === $falsch, 'Alle Blöcke in der Kategorie „Azure-Sync“' . ( $falsch ? ': ' . implode( ', ', $falsch ) : '' ) );

// Besucher mit SSO.
wp_set_current_user( 0 );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;
Anmeldeblock::nummer_zuruecksetzen();
$html = az_anmeldung();
az_pruefen( str_contains( $html, 'wp-block-hbaes-azuresync-anmeldung' ) && str_contains( $html, 'hbaes-azuresync-sso-button' ) && 4 === substr_count( $html, '<rect' ), 'Microsoft-Button mit Logo' );
az_pruefen( str_contains( $html, 'action=' . Sso::AKTION ) && str_contains( $html, 'redirect_to=' ), 'Button startet SSO mit Ziel' );
az_pruefen( str_contains( $html, '<details class="hbaes-azuresync-anmeldung-passwort">' ) && str_contains( $html, 'id="hbaes-azuresync-anmeldung-1"' ) && str_contains( $html, 'hbaes-azuresync-sso-trenner' ), 'Passwort aufklappbar (details), Trenner' );
az_pruefen( str_contains( $html, 'name="rememberme"' ) && str_contains( $html, 'wp-login.php?action=lostpassword' ), '„Angemeldet bleiben“ und „Passwort vergessen?“' );
$zweiter = az_anmeldung();
az_pruefen( str_contains( $zweiter, 'id="hbaes-azuresync-anmeldung-2"' ) && str_contains( $zweiter, 'id="hbaes-azuresync-benutzer-2"' ), 'Zweiter Block mit eigenen IDs' );
$html = az_anmeldung(
	array(
		'passwort' => 'immer',
		'merken'   => false,
	)
);
az_pruefen( ! str_contains( $html, '<details' ) && str_contains( $html, 'name="pwd"' ) && ! str_contains( $html, 'name="rememberme"' ), 'Passwort immer sichtbar, ohne „Angemeldet bleiben“' );
$html = az_anmeldung( array( 'passwort' => 'nie' ) );
az_pruefen( ! str_contains( $html, 'name="pwd"' ) && ! str_contains( $html, 'hbaes-azuresync-sso-trenner' ) && str_contains( $html, 'hbaes-azuresync-sso-button' ), 'Nur Microsoft' );
$html = az_anmeldung( array( 'ziel' => home_url( '/aztest-ziel/' ) ) );
az_pruefen( str_contains( $html, rawurlencode( home_url( '/aztest-ziel/' ) ) ) && str_contains( $html, 'value="' . esc_attr( home_url( '/aztest-ziel/' ) ) . '"' ), 'Eigenes Ziel für SSO und Formular' );
$html = az_anmeldung( array( 'ziel' => 'https://example.org/fremd' ) );
az_pruefen( ! str_contains( $html, 'example.org' ), 'Fremdes Ziel wird verworfen' );

// Ohne SSO: nur das Formular, auch bei „nie“.
$GLOBALS['az_einstellungen']['sso_aktiv'] = false;
$html                                     = az_anmeldung( array( 'passwort' => 'nie' ) );
az_pruefen( ! str_contains( $html, 'hbaes-azuresync-sso-button' ) && ! str_contains( $html, '<details' ) && str_contains( $html, 'name="pwd"' ), 'Ohne SSO: nur Benutzername und Passwort' );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;

// Angemeldet.
$benutzer = wp_insert_user(
	array(
		'user_login'   => 'aztest_anmeldeblock',
		'user_pass'    => wp_generate_password(),
		'user_email'   => 'aztest_anmeldeblock@example.test',
		'display_name' => 'AZTest Anmeldeblock',
		'role'         => 'subscriber',
	)
);
wp_set_current_user( $benutzer );
$html = az_anmeldung();
az_pruefen( str_contains( $html, 'Angemeldet als' ) && str_contains( $html, 'AZTest Anmeldeblock' ) && str_contains( $html, 'action=logout' ) && ! str_contains( $html, 'name="pwd"' ), 'Angemeldet: Name und „Abmelden“' );
az_pruefen( '' === trim( az_anmeldung( array( 'angemeldet' => 'nichts' ) ) ), 'Angemeldet mit „Nichts anzeigen“: keine Ausgabe' );
wp_set_current_user( 0 );
