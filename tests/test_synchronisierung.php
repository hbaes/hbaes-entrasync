<?php
/**
 * Abgleich: anlegen, aktualisieren, verknüpfen, deaktivieren, reaktivieren, Schutzmechanismen.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

// Probelauf ändert nichts.
$GLOBALS['az_entra'] = array(
	az_entra_benutzer( 'anna' ),
	az_entra_benutzer( 'bert' ),
	az_entra_benutzer( 'carl', array( 'accountEnabled' => false ) ),
);
$e                   = az_sync( true );
az_pruefen( 2 === $e['angelegt'] && 'erfolg' === $e['status'], 'Probelauf zählt 2 neue Benutzer' );
az_pruefen( false === az_wp_benutzer( 'anna' ), 'Probelauf legt nichts an' );

// Anlegen.
$e    = az_sync();
$anna = az_wp_benutzer( 'anna' );
az_pruefen( 2 === $e['angelegt'], 'Zwei Benutzer angelegt' );
az_pruefen( $anna instanceof WP_User && array( 'subscriber' ) === array_values( $anna->roles ), 'Anna hat die Standardrolle' );
az_pruefen( $anna && 'aztest-anna' === get_user_meta( $anna->ID, Synchronisierung::META_OBJEKT_ID, true ), 'Anna ist mit der Objekt-ID verknüpft' );
az_pruefen( $anna && 'Anna Test' === $anna->display_name && 'Anna' === $anna->first_name, 'Name übernommen' );
az_pruefen( false === az_wp_benutzer( 'carl' ), 'Deaktivierter Entra-Benutzer wird nicht angelegt' );

// Zweiter Lauf ohne Änderungen.
$e = az_sync();
az_pruefen( 0 === $e['angelegt'] && 0 === $e['aktualisiert'] && 3 === $e['unveraendert'], 'Zweiter Lauf ändert nichts (Carl zählt als unverändert)' );

// Aktualisieren.
$GLOBALS['az_entra'][0] = az_entra_benutzer(
	'anna',
	array(
		'surname'     => 'Neu',
		'displayName' => 'Anna Neu',
	)
);
$e                      = az_sync();
$anna                   = az_wp_benutzer( 'anna' );
az_pruefen( 1 === $e['aktualisiert'] && 'Neu' === $anna->last_name && 'Anna Neu' === $anna->display_name, 'Namensänderung übernommen' );
az_pruefen( in_array( 'Aktualisiert (1): aztest_anna@example.test (Nachname, Anzeigename)', $e['details'], true ), 'Details: geänderte Felder' );

// Verknüpfen über die E-Mail statt Duplikat.
$dora_id               = wp_insert_user(
	array(
		'user_login' => 'aztest_dora_alt',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'aztest_dora@example.test',
		'role'       => 'author',
	)
);
$GLOBALS['az_entra'][] = az_entra_benutzer( 'dora' );
$e                     = az_sync();
az_pruefen( 0 === $e['angelegt'], 'Dora wird nicht doppelt angelegt' );
az_pruefen( 'aztest-dora' === get_user_meta( $dora_id, Synchronisierung::META_OBJEKT_ID, true ), 'Dora über E-Mail verknüpft' );

// Deaktivieren (accountEnabled = false), Anmeldung gesperrt, Rollen gemerkt.
$GLOBALS['az_entra'][3] = az_entra_benutzer( 'dora', array( 'accountEnabled' => false ) );
$e                      = az_sync();
$dora                   = az_wp_benutzer( 'dora' );
az_pruefen( 1 === $e['deaktiviert'] && array() === $dora->roles, 'Dora deaktiviert, keine Rolle mehr' );
az_pruefen( in_array( 'Deaktiviert (1): aztest_dora_alt (in Entra ID deaktiviert)', $e['details'], true ), 'Details: deaktiviert mit Grund' );
az_pruefen( Synchronisierung::ist_deaktiviert( $dora_id ), 'Deaktiviert-Markierung gesetzt' );
az_pruefen( is_wp_error( apply_filters( 'authenticate', $dora, 'aztest_dora_alt', 'x' ) ), 'Anmeldung deaktivierter Benutzer verweigert' );
az_pruefen( apply_filters( 'authenticate', $anna, 'aztest_anna', 'x' ) instanceof WP_User, 'Anmeldung aktiver Benutzer nicht beeinflusst' );

// Reaktivieren stellt die alte Rolle wieder her.
$GLOBALS['az_entra'][3] = az_entra_benutzer( 'dora' );
$e                      = az_sync();
$dora                   = az_wp_benutzer( 'dora' );
az_pruefen( 1 === $e['reaktiviert'] && array( 'author' ) === array_values( $dora->roles ), 'Dora reaktiviert mit Rolle author' );
az_pruefen( ! Synchronisierung::ist_deaktiviert( $dora_id ), 'Deaktiviert-Markierung entfernt' );

// Fehlende Benutzer deaktivieren, Administratoren nie.
$admin_id = wp_insert_user(
	array(
		'user_login' => 'aztest_admin',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'aztest_admin@example.test',
		'role'       => 'administrator',
	)
);
update_user_meta( $admin_id, Synchronisierung::META_OBJEKT_ID, 'aztest-admin-weg' );
unset( $GLOBALS['az_entra'][0] ); // Anna fehlt.
$e = az_sync();
az_pruefen( 1 === $e['deaktiviert'] && Synchronisierung::ist_deaktiviert( $anna->ID ), 'Fehlende Anna deaktiviert' );
az_pruefen( in_array( 'Deaktiviert (1): aztest_anna@example.test (fehlt in Entra ID)', $e['details'], true ), 'Details: fehlender Benutzer deaktiviert' );
az_pruefen( in_array( 'administrator', az_wp_benutzer( 'admin' )->roles, true ), 'Fehlender Administrator bleibt Administrator' );

// Option aus: fehlende bleiben aktiv.
$GLOBALS['az_einstellungen']['fehlende_deaktivieren'] = false;
unset( $GLOBALS['az_entra'][1] ); // Bert fehlt.
$e = az_sync();
az_pruefen( 0 === $e['deaktiviert'] && ! Synchronisierung::ist_deaktiviert( az_wp_benutzer( 'bert' )->ID ), 'Ohne Option wird nicht deaktiviert' );
$GLOBALS['az_einstellungen']['fehlende_deaktivieren'] = true;

// Leere Antwort deaktiviert niemanden.
$GLOBALS['az_entra'] = array();
$e                   = az_sync();
az_pruefen( 0 === $e['deaktiviert'] && 'teilweise' === $e['status'], 'Leere Graph-Antwort deaktiviert niemanden' );
az_pruefen( ! Synchronisierung::ist_deaktiviert( az_wp_benutzer( 'bert' )->ID ), 'Bert bleibt nach leerer Antwort aktiv' );

// Graph-Fehler.
$GLOBALS['az_entra']     = array( az_entra_benutzer( 'bert' ) );
$GLOBALS['az_http_code'] = 500;
$e                       = az_sync();
az_pruefen( 'fehler' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'AZTEST-Fehler' ), 'Graph-Fehler 500 wird gemeldet' );
az_pruefen( false !== get_transient( Plugin::instanz()->graph->token_schluessel() ), 'Token bleibt bei 500 im Cache' );

// 403: Token verwerfen (neue Administratorzustimmung braucht ein neues Token), Hinweis in der Meldung.
$GLOBALS['az_http_code'] = 403;
$e                       = az_sync();
az_pruefen( 'fehler' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'Administratorzustimmung' ), 'Graph-Fehler 403 nennt die Ursache' );
az_pruefen( false === get_transient( Plugin::instanz()->graph->token_schluessel() ), 'Token wird bei 403 verworfen' );
$GLOBALS['az_http_code'] = 200;
az_sync(); // Neues Token holen.

// Token wird gecacht.
$GLOBALS['az_anfragen'] = array();
az_sync();
az_pruefen( ! in_array( 'token', $GLOBALS['az_anfragen'], true ), 'Token aus dem Cache, keine neue Anmeldung' );

// Sperre gegen parallele Läufe.
$GLOBALS['az_sperre_gesetzt'] = add_option( Synchronisierung::SPERRE, time(), '', false );
$e                            = az_sync();
az_pruefen( 'uebersprungen' === $e['status'], 'Laufender Abgleich sperrt zweiten Lauf' );
delete_option( Synchronisierung::SPERRE );
$GLOBALS['az_sperre_gesetzt'] = false;
update_option( Synchronisierung::SPERRE, time() - HOUR_IN_SECONDS, false );
$e = az_sync();
az_pruefen( 'erfolg' === $e['status'] && false === get_option( Synchronisierung::SPERRE ), 'Verwaiste Sperre wird übernommen und gelöst' );

// Einzelabgleich (Anmeldung).
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'bert', array( 'givenName' => 'Berthold' ) ) );
$aktion              = Plugin::instanz()->synchronisierung->benutzer_aktualisieren( az_wp_benutzer( 'bert' ), 'test' );
az_pruefen( 'aktualisiert' === $aktion && 'Berthold' === az_wp_benutzer( 'bert' )->first_name, 'Einzelabgleich übernimmt Vornamen' );
$GLOBALS['az_entra'] = array();
$aktion              = Plugin::instanz()->synchronisierung->benutzer_aktualisieren( az_wp_benutzer( 'bert' ), 'test' );
az_pruefen( 'deaktiviert' === $aktion, 'Einzelabgleich deaktiviert in Entra gelöschten Benutzer (404)' );

// Protokoll.
$zeilen = Plugin::instanz()->protokoll->letzte( 1 );
az_pruefen( isset( $zeilen[0] ) && 'test' === $zeilen[0]->ausloeser, 'Protokolleintrag geschrieben' );
