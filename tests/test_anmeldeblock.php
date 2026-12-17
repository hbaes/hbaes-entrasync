<?php
/**
 * Block „Entra-Anmeldung“ und Blockkategorie „Sync for Microsoft Entra ID“.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Anmeldeblock;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Sso;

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
			'blockName'    => 'hbaes-entrasync/anmeldung',
			'attrs'        => $attribute,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		)
	);
}

// Kategorie und Registrierung.
$typ = WP_Block_Type_Registry::get_instance()->get_registered( 'hbaes-entrasync/anmeldung' );
az_pruefen( null !== $typ, 'Block registriert' );
$kategorien = apply_filters( 'block_categories_all', array(), null );
az_pruefen( in_array( Plugin::BLOCKKATEGORIE, array_column( $kategorien, 'slug' ), true ), 'Blockkategorie „Sync for Microsoft Entra ID“ registriert' );
az_pruefen( 1 === count( array_keys( array_column( Plugin::blockkategorie( $kategorien ), 'slug' ), Plugin::BLOCKKATEGORIE, true ) ), 'Kategorie nicht doppelt' );
$falsch = array();
foreach ( array( 'profil', 'profilfeld', 'profilliste', 'anmeldung' ) as $name ) {
	$block = WP_Block_Type_Registry::get_instance()->get_registered( 'hbaes-entrasync/' . $name );
	if ( ! $block || Plugin::BLOCKKATEGORIE !== $block->category ) {
		$falsch[] = $name;
	}
}
az_pruefen( array() === $falsch, 'Alle Blöcke in der Kategorie „Sync for Microsoft Entra ID“' . ( $falsch ? ': ' . implode( ', ', $falsch ) : '' ) );

// Besucher mit SSO.
wp_set_current_user( 0 );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;
Anmeldeblock::nummer_zuruecksetzen();
$html = az_anmeldung();
az_pruefen( str_contains( $html, 'wp-block-hbaes-entrasync-anmeldung' ) && str_contains( $html, 'hbaes-entrasync-sso-button' ) && 4 === substr_count( $html, '<rect' ), 'Microsoft-Button mit Logo' );
az_pruefen( str_contains( $html, 'action=' . Sso::AKTION ) && str_contains( $html, 'redirect_to=' ), 'Button startet SSO mit Ziel' );
az_pruefen( str_contains( $html, '<details class="hbaes-entrasync-anmeldung-passwort">' ) && str_contains( $html, 'id="hbaes-entrasync-anmeldung-1"' ) && str_contains( $html, 'hbaes-entrasync-sso-trenner' ), 'Passwort aufklappbar (details), Trenner' );
az_pruefen( str_contains( $html, 'name="rememberme"' ) && str_contains( $html, 'wp-login.php?action=lostpassword' ), '„Angemeldet bleiben“ und „Passwort vergessen?“' );
$zweiter = az_anmeldung();
az_pruefen( str_contains( $zweiter, 'id="hbaes-entrasync-anmeldung-2"' ) && str_contains( $zweiter, 'id="hbaes-entrasync-benutzer-2"' ), 'Zweiter Block mit eigenen IDs' );
$html = az_anmeldung(
	array(
		'passwort' => 'immer',
		'merken'   => false,
	)
);
az_pruefen( ! str_contains( $html, '<details' ) && str_contains( $html, 'name="pwd"' ) && ! str_contains( $html, 'name="rememberme"' ), 'Passwort immer sichtbar, ohne „Angemeldet bleiben“' );
$html = az_anmeldung( array( 'passwort' => 'nie' ) );
az_pruefen( ! str_contains( $html, 'name="pwd"' ) && ! str_contains( $html, 'hbaes-entrasync-sso-trenner' ) && str_contains( $html, 'hbaes-entrasync-sso-button' ), 'Nur Microsoft' );
$html = az_anmeldung( array( 'ziel' => home_url( '/aztest-ziel/' ) ) );
az_pruefen( str_contains( $html, rawurlencode( home_url( '/aztest-ziel/' ) ) ) && str_contains( $html, 'value="' . esc_attr( home_url( '/aztest-ziel/' ) ) . '"' ), 'Eigenes Ziel für SSO und Formular' );
$html = az_anmeldung( array( 'ziel' => 'https://example.org/fremd' ) );
az_pruefen( ! str_contains( $html, 'example.org' ), 'Fremdes Ziel wird verworfen' );

// Ohne SSO: nur das Formular, auch bei „nie“.
$GLOBALS['az_einstellungen']['sso_aktiv'] = false;
$html                                     = az_anmeldung( array( 'passwort' => 'nie' ) );
az_pruefen( ! str_contains( $html, 'hbaes-entrasync-sso-button' ) && ! str_contains( $html, '<details' ) && str_contains( $html, 'name="pwd"' ), 'Ohne SSO: nur Benutzername und Passwort' );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;

// Fehlermeldung im Block (feste Texte, nur im Block mit der passenden Nummer).
Anmeldeblock::nummer_zuruecksetzen();
$_GET[ Anmeldeblock::PARAMETER_FEHLER ] = 'falsch';
$_GET[ Anmeldeblock::PARAMETER_BLOCK ]  = '2';
$erster                                 = az_anmeldung();
$zweiter                                = az_anmeldung();
az_pruefen( ! str_contains( $erster, 'hbaes-entrasync-anmeldung-fehler' ) && str_contains( $zweiter, 'role="alert"' ) && str_contains( $zweiter, 'Benutzername oder Passwort ist falsch.' ), 'Meldung nur im Block mit der passenden Nummer' );
az_pruefen( str_contains( $zweiter, '<details class="hbaes-entrasync-anmeldung-passwort" open>' ), 'Bei Fehler ist die Passwortanmeldung aufgeklappt' );
Anmeldeblock::nummer_zuruecksetzen();
$_GET[ Anmeldeblock::PARAMETER_FEHLER ] = '<script>';
$_GET[ Anmeldeblock::PARAMETER_BLOCK ]  = '1';
az_pruefen( ! str_contains( az_anmeldung(), 'hbaes-entrasync-anmeldung-fehler' ), 'Unbekannter Code: keine Meldung, kein Text aus der Adresse' );
$_SERVER['REQUEST_URI'] = '/aztest-seite/?x=1&' . Anmeldeblock::PARAMETER_FEHLER . '=falsch&' . Anmeldeblock::PARAMETER_BLOCK . '=1';
az_pruefen( home_url( '/aztest-seite/?x=1' ) === Anmeldeblock::ziel( '' ), 'Ziel ohne alten Fehlercode' );
unset( $_GET[ Anmeldeblock::PARAMETER_FEHLER ], $_GET[ Anmeldeblock::PARAMETER_BLOCK ] );
Anmeldeblock::nummer_zuruecksetzen();
$html = az_anmeldung();
az_pruefen( str_contains( $html, 'name="' . Anmeldeblock::FELD_BLOCK . '" value="1"' ) && str_contains( $html, 'name="' . Anmeldeblock::FELD_ZURUECK . '"' ), 'Formular mit Markierung und Rücksprung' );

// Anmeldung aus dem Block verarbeiten (ohne Cookies zu senden).
add_filter( 'send_auth_cookies', '__return_false' );
$seite = home_url( '/aztest-seite/' );
$basis = array(
	Anmeldeblock::FELD_BLOCK   => '3',
	Anmeldeblock::FELD_ZURUECK => add_query_arg( Anmeldeblock::PARAMETER_FEHLER, 'leer', $seite ),
	'redirect_to'              => home_url( '/aztest-ziel/' ),
);
$url   = Anmeldeblock::verarbeiten(
	$basis + array(
		'log' => '',
		'pwd' => '',
	)
);
az_pruefen( str_starts_with( $url, $seite . '?' ) && str_contains( $url, Anmeldeblock::PARAMETER_FEHLER . '=leer' ) && str_contains( $url, Anmeldeblock::PARAMETER_BLOCK . '=3' ) && str_ends_with( $url, '#hbaes-entrasync-fehler-3' ), 'Leere Felder: zurück mit „leer“ (alter Code entfernt)' );
$url  = Anmeldeblock::verarbeiten(
	$basis + array(
		'log' => 'aztest_gibtsnicht',
		'pwd' => 'x',
	)
);
$url2 = Anmeldeblock::verarbeiten(
	$basis + array(
		'log' => 'aztest_anmeldeblock_pw',
		'pwd' => 'falsch',
	)
);
az_pruefen( str_contains( $url, '=falsch' ) && str_contains( $url2, '=falsch' ), 'Unbekannter Benutzer und falsches Passwort: dieselbe Meldung' );
$pw    = wp_generate_password( 20 );
$pw_id = wp_insert_user(
	array(
		'user_login' => 'aztest_anmeldeblock_pw',
		'user_pass'  => $pw,
		'user_email' => 'aztest_anmeldeblock_pw@example.test',
		'role'       => 'subscriber',
	)
);
$url   = Anmeldeblock::verarbeiten(
	$basis + array(
		'log' => 'aztest_anmeldeblock_pw',
		'pwd' => $pw,
	)
);
az_pruefen( home_url( '/aztest-ziel/' ) === $url, 'Richtiges Passwort: weiter zum Ziel' );
$url = Anmeldeblock::verarbeiten(
	array_merge(
		$basis,
		array(
			'redirect_to'              => 'https://example.org/',
			Anmeldeblock::FELD_ZURUECK => 'https://example.org/x',
		)
	) + array(
		'log' => 'aztest_anmeldeblock_pw',
		'pwd' => $pw,
	)
);
az_pruefen( home_url( '/' ) === $url, 'Fremde Ziele und Rücksprünge werden verworfen' );
update_user_meta( $pw_id, 'hbaes_entrasync_deaktiviert', 1 );
$url = Anmeldeblock::verarbeiten(
	$basis + array(
		'log' => 'aztest_anmeldeblock_pw',
		'pwd' => $pw,
	)
);
az_pruefen( str_contains( $url, '=deaktiviert' ), 'Deaktivierter Benutzer: eigene Meldung' );
az_pruefen( '' !== Anmeldeblock::meldung( 'deaktiviert' ) && '' === Anmeldeblock::meldung( 'quatsch' ), 'meldung(): nur feste Codes' );
wp_set_current_user( 0 );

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
