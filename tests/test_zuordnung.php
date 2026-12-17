<?php
/**
 * Nur Gruppenabgleich, Gruppenrollen bei der Anmeldung, Zuordnung lokaler Konten, Option „Neue Benutzer anlegen“.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Gruppen;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$sync      = Plugin::instanz()->synchronisierung;
$redaktion = Gruppen::rollen_slug( 'aztest-redaktion' );
$team      = Gruppen::rollen_slug( 'aztest-team' );
$objekt_id = static fn( WP_User $u ): string => (string) get_user_meta( $u->ID, Synchronisierung::META_OBJEKT_ID, true );

// Lokale Konten ohne Verknüpfung, deren E-Mail nicht zu Entra passt.
$lokal_login = wp_insert_user(
	array(
		'user_login' => 'aztest_lena',
		'user_email' => 'aztest_lena_lokal@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
$lokal_map   = wp_insert_user(
	array(
		'user_login' => 'aztest_max_lokal',
		'user_email' => 'aztest_max_privat@example.test',
		'user_pass'  => wp_generate_password(),
		'role'       => 'author',
	)
);

$GLOBALS['az_entra']   = array(
	az_entra_benutzer( 'anna' ),
	az_entra_benutzer( 'lena', array( 'mail' => 'aztest_lena_firma@example.test' ) ), // UPN aztest_lena@example.test.
	az_entra_benutzer( 'max', array( 'mail' => 'aztest_max_firma@example.test' ) ),
);
$GLOBALS['az_gruppen'] = array(
	'aztest-redaktion' => array(
		'name'       => 'Redaktion',
		'mitglieder' => array( 'aztest-anna', 'aztest-lena', 'aztest-max' ),
	),
);

// Option „Neue Benutzer anlegen“ aus, ohne Zuordnung: niemand wird angelegt oder verknüpft.
$GLOBALS['az_einstellungen']['benutzer_anlegen'] = false;
$e = az_sync();
az_pruefen( 0 === $e['angelegt'] && ! az_wp_benutzer( 'anna' ) && str_contains( implode( ' ', $e['hinweise'] ), '3 ohne WordPress-Konto nicht angelegt' ), 'Option aus: niemand angelegt, Hinweis' );
az_pruefen( '' === $objekt_id( get_userdata( $lokal_login ) ), 'Ohne Login-Zuordnung bleibt Lena unverknüpft' );

// Zuordnung über den Benutzernamen (Teil des UPN vor dem @) und über die Kontenzuordnung.
$GLOBALS['az_einstellungen']['login_zuordnen']  = true;
$GLOBALS['az_einstellungen']['kontenzuordnung'] = array( 'aztest_max_lokal = AZTEST_MAX@example.test' );
$e = az_sync( true );
az_pruefen( 2 === $e['aktualisiert'] && '' === $objekt_id( get_userdata( $lokal_login ) ), 'Probelauf zählt, verknüpft aber nicht' );
$e = az_sync();
az_pruefen( 'aztest-lena' === $objekt_id( get_userdata( $lokal_login ) ), 'Lena über den Benutzernamen verknüpft' );
az_pruefen( 'aztest-max' === $objekt_id( get_userdata( $lokal_map ) ), 'Max über die Kontenzuordnung verknüpft' );
az_pruefen( 'aztest_lena_firma@example.test' === get_userdata( $lokal_login )->user_email && in_array( 'editor', get_userdata( $lokal_login )->roles, true ), 'Lena: E-Mail aus Entra, Rolle editor bleibt' );
az_pruefen( in_array( $redaktion, get_userdata( $lokal_login )->roles, true ) && in_array( $redaktion, get_userdata( $lokal_map )->roles, true ), 'Zugeordnete lokale Konten bekommen Gruppenrollen' );
az_pruefen( ! az_wp_benutzer( 'anna' ), 'Anna weiterhin nicht angelegt' );

// Mehrdeutiger Benutzername wird nicht zugeordnet.
$GLOBALS['az_entra'][] = az_entra_benutzer(
	'zoe',
	array(
		'userPrincipalName' => 'aztest_zoe@example.test',
		'mail'              => 'aztest_zoe_x@example.test',
	)
);
$zoe1                  = wp_insert_user(
	array(
		'user_login' => 'aztest_zoe',
		'user_email' => 'aztest_zoe1@example.test',
		'user_pass'  => wp_generate_password(),
	)
);
$zoe2                  = wp_insert_user(
	array(
		'user_login' => 'aztest_zoe@example.test',
		'user_email' => 'aztest_zoe2@example.test',
		'user_pass'  => wp_generate_password(),
	)
);
az_sync();
az_pruefen( '' === $objekt_id( get_userdata( $zoe1 ) ) && '' === $objekt_id( get_userdata( $zoe2 ) ), 'Zwei passende Benutzernamen → keine Zuordnung' );
array_pop( $GLOBALS['az_entra'] );

// Nur Gruppenabgleich: Mitgliedschaft geändert, Benutzerdaten bleiben.
$GLOBALS['az_einstellungen']['benutzer_anlegen']         = true;
$GLOBALS['az_gruppen']['aztest-team']                    = array(
	'name'       => 'Team',
	'mitglieder' => array( 'aztest-max' ),
);
$GLOBALS['az_gruppen']['aztest-redaktion']['mitglieder'] = array( 'aztest-anna', 'aztest-max' );
$GLOBALS['az_entra'][2]                                  = az_entra_benutzer(
	'max',
	array(
		'mail'      => 'aztest_max_firma@example.test',
		'givenName' => 'Maximilian',
	)
);
$GLOBALS['az_anfragen']                                  = array();
$e = $sync->gruppen_ausfuehren( 'test', true );
az_pruefen( true === $e['nur_gruppen'] && 1 === $e['gruppen']['angelegt'] && ! wp_roles()->is_role( $team ), 'Probelauf (nur Gruppen) ändert nichts' );
$e    = $sync->gruppen_ausfuehren( 'test' );
$lena = get_userdata( $lokal_login );
$max  = get_userdata( $lokal_map );
az_pruefen( 'erfolg' === $e['status'] && in_array( $team, $max->roles, true ) && ! in_array( $redaktion, $lena->roles, true ), 'Nur Gruppen: Team zugewiesen, Redaktion bei Lena entzogen' );
az_pruefen( 'Maximilian' !== $max->first_name && ! az_wp_benutzer( 'anna' ), 'Nur Gruppen: keine Benutzer angelegt oder aktualisiert' );
az_pruefen( ! array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => preg_match( '#/users\?#', $u ) ), 'Nur Gruppen: keine Benutzerliste abgefragt' );
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = false;
$e = $sync->gruppen_ausfuehren( 'test' );
az_pruefen( 'fehler' === $e['status'], 'Nur Gruppen bei ausgeschalteter Option → fehler' );
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = true;

// Anmeldung: Gruppenrollen nur dieses Benutzers.
$GLOBALS['az_gruppen']['aztest-redaktion']['mitglieder'] = array( 'aztest-lena' );
$GLOBALS['az_gruppen']['aztest-neu']                     = array(
	'name'       => 'Neu',
	'mitglieder' => array( 'aztest-lena' ),
);
$aktion = $sync->benutzer_aktualisieren( get_userdata( $lokal_login ), 'test' );
$lena   = get_userdata( $lokal_login );
az_pruefen( 'aktualisiert' === $aktion && in_array( $redaktion, $lena->roles, true ) && in_array( Gruppen::rollen_slug( 'aztest-neu' ), $lena->roles, true ), 'Anmeldung: Lena bekommt Redaktion und neue Rolle' );
az_pruefen( 'Entra: Neu' === ( wp_roles()->get_names()[ Gruppen::rollen_slug( 'aztest-neu' ) ] ?? '' ), 'Anmeldung legt fehlende Entra-Rolle an' );
az_pruefen( in_array( $redaktion, get_userdata( $lokal_map )->roles, true ), 'Anmeldung von Lena ändert Max nicht' );
$GLOBALS['az_gruppen']['aztest-redaktion']['mitglieder'] = array();
$sync->benutzer_aktualisieren( get_userdata( $lokal_login ), 'test' );
az_pruefen( ! in_array( $redaktion, get_userdata( $lokal_login )->roles, true ) && wp_roles()->is_role( $redaktion ), 'Anmeldung entzieht Rolle, löscht sie aber nicht' );
$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && str_contains( (string) $zeile->meldung, '1 entzogen' ), 'Anmeldung protokolliert Gruppenänderung' );

// Graph-Fehler bei der Anmeldung stört nicht.
$GLOBALS['az_http_code'] = 500;
$aktion                  = $sync->benutzer_aktualisieren( get_userdata( $lokal_login ), 'test' );
az_pruefen( '' === $aktion, 'Graph-Fehler bei der Anmeldung wird geschluckt' );
$GLOBALS['az_http_code'] = 200;
