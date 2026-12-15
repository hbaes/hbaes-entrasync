<?php
/**
 * Entra-Gruppen als WordPress-Rollen „Azure: …“: anlegen, zuweisen, entziehen, umbenennen, löschen.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Gruppen;
use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$redaktion = Gruppen::rollen_slug( 'aztest-redaktion' );
$alle      = Gruppen::rollen_slug( 'aztest-alle' );
$rollen    = static fn( string $kurz ): array => array_values( az_wp_benutzer( $kurz )->roles );

az_pruefen( 'azure_aztestredaktion' === $redaktion, 'Rollen-Slug aus der Objekt-ID' );

$GLOBALS['az_entra']   = array( az_entra_benutzer( 'anna' ), az_entra_benutzer( 'bert' ), az_entra_benutzer( 'carl' ) );
$GLOBALS['az_gruppen'] = array(
	'aztest-redaktion' => array(
		'name'       => 'Redaktion',
		'mitglieder' => array( 'aztest-anna' ),
	),
	// Transitiv: Graph liefert bei transitiveMembers auch Mitglieder verschachtelter Gruppen.
	'aztest-alle'      => array(
		'name'       => 'Alle',
		'mitglieder' => array( 'aztest-anna', 'aztest-bert', 'aztest-fremd' ),
	),
);

// Probelauf: zählt, legt aber keine Rollen an.
$e = az_sync( true );
az_pruefen( null !== $e['gruppen'] && 2 === $e['gruppen']['angelegt'], 'Probelauf zählt 2 neue Rollen' );
az_pruefen( ! wp_roles()->is_role( $redaktion ), 'Probelauf legt keine Rolle an' );

// Erster Lauf: Benutzer und Rollen anlegen, Rollen zusätzlich zur Hauptrolle zuweisen.
$e = az_sync();
az_pruefen( 'erfolg' === $e['status'] && 3 === $e['angelegt'], 'Benutzer angelegt' );
az_pruefen( 'Azure: Redaktion' === ( wp_roles()->get_names()[ $redaktion ] ?? '' ), 'Rolle „Azure: Redaktion“ angelegt' );
az_pruefen( array() === get_role( $redaktion )->capabilities, 'Azure-Rolle ohne Rechte' );
az_pruefen( array( 'subscriber', $redaktion, $alle ) == $rollen( 'anna' ), 'Anna: Hauptrolle plus beide Azure-Rollen' ); // phpcs:ignore Universal.Operators.StrictComparisons -- Reihenfolge egal.
az_pruefen( array( 'subscriber', $alle ) === $rollen( 'bert' ), 'Bert: Hauptrolle plus „Azure: Alle“' );
az_pruefen( array( 'subscriber' ) === $rollen( 'carl' ), 'Carl ohne Gruppe nur mit Hauptrolle' );
az_pruefen( 3 === $e['gruppen']['zugewiesen'] && str_contains( implode( ' ', $e['hinweise'] ), 'Gruppen: 2' ), 'Zähler und Hinweis im Ergebnis' );
az_pruefen( ! empty( get_users( array( 'role' => $alle ) ) ) && ! array_filter( get_users( array( 'role' => $alle ) ), static fn( $u ) => ! str_starts_with( $u->user_login, 'aztest_' ) ), 'Nur Testbenutzer haben die Testrolle (fremdes Mitglied ohne WP-Konto ignoriert)' );

// Zweiter Lauf ändert nichts.
$e = az_sync();
az_pruefen( 0 === $e['gruppen']['angelegt'] && 0 === $e['gruppen']['zugewiesen'] && 0 === $e['gruppen']['entzogen'], 'Zweiter Lauf ändert keine Rollen' );

// Andere Rollen bleiben unangetastet.
az_wp_benutzer( 'bert' )->add_role( 'editor' );
$e = az_sync();
az_pruefen( in_array( 'editor', $rollen( 'bert' ), true ) && 0 === $e['gruppen']['entzogen'], 'Fremde Rolle „editor“ bleibt erhalten' );

// Mitgliedschaft entfernt → Rolle entzogen; Gruppe umbenannt → Rollenname folgt.
$GLOBALS['az_gruppen']['aztest-redaktion'] = array(
	'name'       => 'Online-Redaktion',
	'mitglieder' => array( 'aztest-carl' ),
);
$e = az_sync();
az_pruefen( ! in_array( $redaktion, $rollen( 'anna' ), true ) && in_array( $redaktion, $rollen( 'carl' ), true ), 'Mitgliedschaft von Anna zu Carl gewechselt' );
az_pruefen( 'Azure: Online-Redaktion' === ( wp_roles()->get_names()[ $redaktion ] ?? '' ) && 1 === $e['gruppen']['umbenannt'], 'Rolle umbenannt, Slug unverändert' );
$details = implode( "\n", $e['details'] );
az_pruefen( str_contains( $details, 'Azure-Rollen entzogen (1): aztest_anna@example.test: Azure: Online-Redaktion' ) && str_contains( $details, 'Azure-Rollen zugewiesen (1): aztest_carl@example.test: Azure: Online-Redaktion' ), 'Details: wem welche Azure-Rolle entzogen bzw. zugewiesen wurde' );
az_pruefen( str_contains( $details, 'Azure-Rollen umbenannt (1): Azure: Redaktion → Azure: Online-Redaktion' ) && ! isset( $e['gruppen']['details'] ), 'Details: umbenannte Rolle, nicht in den Gruppenzählern' );

// Deaktivierte Benutzer bekommen keine Azure-Rollen.
$GLOBALS['az_entra'][2] = az_entra_benutzer( 'carl', array( 'accountEnabled' => false ) );
az_sync();
$carl = az_wp_benutzer( 'carl' );
az_pruefen( Synchronisierung::ist_deaktiviert( $carl->ID ) && array() === array_values( $carl->roles ), 'Deaktivierter Carl ohne Rollen' );

// Gruppe gelöscht → Rolle entzogen und entfernt; Reaktivierung stellt nur noch vorhandene Rollen her.
unset( $GLOBALS['az_gruppen']['aztest-redaktion'] );
$GLOBALS['az_entra'][2] = az_entra_benutzer( 'carl' );
$e                      = az_sync();
az_pruefen( 1 === $e['gruppen']['geloescht'] && ! wp_roles()->is_role( $redaktion ), 'Rolle der gelöschten Gruppe entfernt' );
az_pruefen( str_contains( implode( "\n", $e['details'] ), 'Azure-Rollen gelöscht (1): Azure: Online-Redaktion' ) && str_contains( implode( "\n", $e['details'] ), 'Reaktiviert (1): aztest_carl@example.test' ), 'Details: gelöschte Rolle und reaktivierter Benutzer' );
az_pruefen( array( 'subscriber' ) === $rollen( 'carl' ), 'Reaktivierter Carl ohne Rolle der gelöschten Gruppe' );

// Leere Gruppenliste löscht nichts.
$GLOBALS['az_gruppen'] = array();
$e                     = az_sync();
az_pruefen( wp_roles()->is_role( $alle ) && 'teilweise' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'keine Gruppen' ), 'Leere Gruppenliste löscht keine Rollen' );

// Option aus: kein Gruppenabgleich.
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = false;
$GLOBALS['az_anfragen']                            = array();
$e = az_sync();
az_pruefen( null === $e['gruppen'] && ! array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_contains( $u, '/groups' ) ), 'Option aus: keine Gruppenabfragen' );
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = true;

// Gruppenfehler (403) macht den Lauf nur „teilweise“, Benutzerabgleich bleibt gültig.
$GLOBALS['az_gruppen'] = array(
	'aztest-alle' => array(
		'name'       => 'Alle',
		'mitglieder' => array(),
	),
);
add_filter(
	'pre_http_request',
	static function ( $vorher, $argumente, $url ) {
		return str_contains( $url, '/v1.0/groups?' )
			? array(
				'headers'  => array(),
				'body'     => '{"error":{"message":"Insufficient privileges"}}',
				'response' => array(
					'code'    => 403,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			)
			: $vorher;
	},
	20,
	3
);
$e = az_sync();
az_pruefen( 'teilweise' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'Gruppen: Graph-Fehler 403' ), 'Gruppenfehler 403 → teilweise' );

// Protokoll enthält den Hinweis.
remove_all_filters( 'pre_http_request', 20 );
az_sync();
$zeile = Hbaes\AzureSync\Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && str_contains( (string) $zeile->meldung, 'Gruppen: 1' ), 'Hinweis im Protokoll' );
