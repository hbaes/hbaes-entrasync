<?php
/**
 * White-/Blacklists für Benutzer und Gruppen im Abgleich.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Gruppen;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$GLOBALS['az_einstellungen']['fehlende_deaktivieren'] = true;
$GLOBALS['az_einstellungen']['gruppen_als_rollen']    = false;
$GLOBALS['az_entra']                                  = array(
	az_entra_benutzer( 'anna' ),
	az_entra_benutzer( 'bert', array( 'displayName' => 'Raum Bert' ) ),
	az_entra_benutzer( 'gast', array( 'userPrincipalName' => 'aztest_gast_x.com#EXT#@aztest.onmicrosoft.com' ) ),
);

// Blacklist: Gäste (UPN) und Räume (Anzeigename) werden nicht angelegt.
$GLOBALS['az_einstellungen']['benutzer_blacklist'] = array( '*#EXT#*', 'raum *' );
$e = az_sync();
az_pruefen( 1 === $e['angelegt'] && az_wp_benutzer( 'anna' ) && ! az_wp_benutzer( 'bert' ) && ! az_wp_benutzer( 'gast' ), 'Blacklist: nur Anna angelegt' );
az_pruefen( str_contains( implode( ' ', $e['hinweise'] ), '2 von 3' ), 'Hinweis nennt ausgeschlossene Benutzer' );

// Whitelist mit % als Platzhalter.
$GLOBALS['az_einstellungen']['benutzer_blacklist'] = array();
$GLOBALS['az_einstellungen']['benutzer_whitelist'] = array( 'aztest_b%', 'nicht-vorhanden@example.test' );
$e = az_sync();
az_pruefen( 1 === $e['angelegt'] && az_wp_benutzer( 'bert' ) && ! az_wp_benutzer( 'gast' ), 'Whitelist: Bert dazu, Gast weiterhin nicht' );
az_pruefen( 1 === $e['deaktiviert'] && Synchronisierung::ist_deaktiviert( az_wp_benutzer( 'anna' )->ID ), 'Nicht mehr zugelassene Anna wird deaktiviert (fehlende deaktivieren)' );

// Einzelabgleich lässt ausgeschlossene Benutzer in Ruhe.
$aktion = Plugin::instanz()->synchronisierung->benutzer_aktualisieren( az_wp_benutzer( 'anna' ), 'test' );
az_pruefen( 'unveraendert' === $aktion, 'Einzelabgleich ignoriert ausgeschlossene Anna' );

// Whitelist schließt alle aus → keine Deaktivierung.
$GLOBALS['az_einstellungen']['benutzer_whitelist'] = array( 'niemand' );
$e = az_sync();
az_pruefen( 0 === $e['deaktiviert'] && ! Synchronisierung::ist_deaktiviert( az_wp_benutzer( 'bert' )->ID ) && 'teilweise' === $e['status'], 'Leeres Filterergebnis deaktiviert niemanden' );

// Listen leer → Anna reaktiviert.
$GLOBALS['az_einstellungen']['benutzer_whitelist'] = array();
$GLOBALS['az_einstellungen']['benutzer_blacklist'] = array( '*#ext#*' );
$e = az_sync();
az_pruefen( 1 === $e['reaktiviert'] && ! az_wp_benutzer( 'gast' ), 'Ohne Whitelist: Anna reaktiviert, Gast bleibt ausgeschlossen' );

// Gruppenlisten.
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = true;
$GLOBALS['az_gruppen']                             = array(
	'aztest-redaktion' => array(
		'name'       => 'Redaktion',
		'mitglieder' => array( 'aztest-anna' ),
	),
	'aztest-alle'      => array(
		'name'       => 'Alle Benutzer',
		'mitglieder' => array( 'aztest-anna', 'aztest-bert' ),
	),
	'aztest-team'      => array(
		'name'       => 'Team Nord',
		'mitglieder' => array( 'aztest-bert' ),
	),
);
$GLOBALS['az_einstellungen']['gruppen_blacklist']  = array( 'Alle *' );
$e = az_sync();
az_pruefen( wp_roles()->is_role( Gruppen::rollen_slug( 'aztest-redaktion' ) ) && ! wp_roles()->is_role( Gruppen::rollen_slug( 'aztest-alle' ) ), 'Gruppen-Blacklist: keine Rolle für „Alle Benutzer“' );
az_pruefen( 2 === $e['gruppen']['gruppen'] && 1 === $e['gruppen']['ausgeschlossen'], 'Zähler: 2 Gruppen, 1 ausgeschlossen' );

// Whitelist über Objekt-ID; bisher vorhandene, nun ausgeschlossene Rollen werden entfernt.
$GLOBALS['az_einstellungen']['gruppen_blacklist'] = array();
$GLOBALS['az_einstellungen']['gruppen_whitelist'] = array( 'aztest-team' );
$e = az_sync();
az_pruefen( wp_roles()->is_role( Gruppen::rollen_slug( 'aztest-team' ) ) && ! wp_roles()->is_role( Gruppen::rollen_slug( 'aztest-redaktion' ) ) && 1 === $e['gruppen']['geloescht'], 'Gruppen-Whitelist: nur „Team Nord“, Redaktion entfernt' );
az_pruefen( ! in_array( Gruppen::rollen_slug( 'aztest-redaktion' ), az_wp_benutzer( 'anna' )->roles, true ), 'Anna verliert die Rolle der ausgeschlossenen Gruppe' );

// Whitelist schließt alle Gruppen aus → nichts gelöscht.
$GLOBALS['az_einstellungen']['gruppen_whitelist'] = array( 'gibt-es-nicht' );
$e = az_sync();
az_pruefen( wp_roles()->is_role( Gruppen::rollen_slug( 'aztest-team' ) ) && str_contains( implode( ' ', $e['fehler'] ), 'schließt alle Gruppen aus' ), 'Leeres Gruppenergebnis löscht keine Rollen' );
