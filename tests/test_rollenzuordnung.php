<?php
/**
 * Rollenzuordnung Entra-Gruppe → WordPress-Rolle und Anpassung vorhandener Rollen.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Profilfelder;
use Hbaes\EntraSync\Rollenschutz;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$sync = Plugin::instanz()->synchronisierung;

// --- Bereinigung der Einstellung ---------------------------------------------------------------------------------

$guid   = '11111111-2222-3333-4444-555555555555';
$zeilen = Einstellungen::rollenzuordnung_bereinigen(
	array(
		array(
			'gruppe' => strtoupper( $guid ),
			'rolle'  => 'editor',
		),
		array(
			'gruppe' => $guid,
			'rolle'  => 'editor',
		),
		array(
			'gruppe' => 'keine-guid',
			'rolle'  => 'editor',
		),
		array(
			'gruppe' => $guid,
			'rolle'  => 'administrator',
		),
		array(
			'gruppe' => $guid,
			'rolle'  => 'entra_irgendwas',
		),
		array(
			'gruppe' => $guid,
			'rolle'  => 'gibt_es_nicht',
		),
		array(
			'gruppe' => '',
			'rolle'  => '',
		),
	)
);
az_pruefen(
	array(
		array(
			'gruppe' => $guid,
			'rolle'  => 'editor',
		),
	) === $zeilen,
	'Bereinigung: nur gültige Zeile bleibt (GUID klein, ohne Duplikat, ohne Administrator/Entra-/unbekannte Rolle)'
);

// --- Abgleich ---------------------------------------------------------------------------------------------------

$GLOBALS['az_einstellungen']['gruppen_als_rollen']     = false;
$GLOBALS['az_einstellungen']['profilfoto_uebernehmen'] = false;
$GLOBALS['az_einstellungen']['rollenzuordnung']        = array(
	array(
		'gruppe' => 'aztest-g-vorstand',
		'rolle'  => 'editor',
	),
	array(
		'gruppe' => 'aztest-g-trainer',
		'rolle'  => 'author',
	),
);
$GLOBALS['az_gruppen']                                 = array(
	'aztest-g-vorstand' => array(
		'name'       => 'Vorstand',
		'mitglieder' => array( 'aztest-anna', 'aztest-dora' ),
	),
	'aztest-g-trainer'  => array(
		'name'       => 'Trainer',
		'mitglieder' => array( 'aztest-anna', 'aztest-ben', 'aztest-fritz' ),
	),
);

/**
 * Legt einen verknüpften Testbenutzer an.
 *
 * @param string   $kurz   Kurzname.
 * @param string[] $rollen Rollen.
 * @return int Benutzer-ID.
 */
function az_verknuepft( string $kurz, array $rollen ): int {
	$id       = wp_insert_user(
		array(
			'user_login'   => 'aztest_' . $kurz,
			'user_pass'    => wp_generate_password(),
			'user_email'   => 'aztest_' . $kurz . '@example.test',
			'first_name'   => ucfirst( $kurz ),
			'last_name'    => 'Test',
			'display_name' => ucfirst( $kurz ) . ' Test',
			'role'         => '',
		)
	);
	$benutzer = get_userdata( $id );
	foreach ( $rollen as $rolle ) {
		$benutzer->add_role( $rolle );
	}
	update_user_meta( $id, Synchronisierung::META_OBJEKT_ID, 'aztest-' . $kurz );
	return $id;
}

/**
 * Rollen eines Testbenutzers, sortiert.
 *
 * @param string $kurz Kurzname.
 * @return string[]
 */
function az_rollen( string $kurz ): array {
	$rollen = array_values( az_wp_benutzer( $kurz )->roles );
	sort( $rollen );
	return $rollen;
}

// Dora ist Administratorin, Emil hat eine von Hand vergebene Rolle, Fritz die Standardrolle und eine von Hand vergebene.
az_verknuepft( 'dora', array( 'administrator' ) );
az_verknuepft( 'emil', array( 'contributor' ) );
az_verknuepft( 'fritz', array( 'subscriber', 'contributor' ) );
foreach ( array( 'anna', 'ben', 'carl', 'dora', 'emil', 'fritz' ) as $kurz ) {
	$GLOBALS['az_entra'][] = az_entra_benutzer( $kurz );
}

$e = az_sync( true );
az_pruefen( 3 === $e['angelegt'] && false === get_user_by( 'login', 'aztest_anna' ), 'Probelauf: 3 würden angelegt, nichts geändert' );
az_pruefen( array( 'contributor', 'subscriber' ) === az_rollen( 'fritz' ), 'Probelauf ändert keine Rollen' );
az_pruefen( str_contains( implode( ' ', $e['hinweise'] ), 'Rollenzuordnung: 1 Rollen zugewiesen, 1 entzogen' ), 'Probelauf nennt die Rollenänderungen (Fritz)' );
$details = implode( "\n", $e['details'] );
az_pruefen( str_contains( $details, 'Angelegt (3): aztest_anna@example.test' ), 'Probelauf-Details: anzulegende Benutzer mit UPN' );
az_pruefen( str_contains( $details, 'Rollen entzogen (1): aztest_fritz: subscriber' ) && str_contains( $details, 'Rollen zugewiesen (1): aztest_fritz: author' ), 'Probelauf-Details: wem welche Rolle zugewiesen bzw. entzogen würde' );

$e = az_sync();
az_pruefen( 'erfolg' === $e['status'] && 3 === $e['angelegt'], 'Abgleich: 3 angelegt' );
az_pruefen( array( 'author', 'editor' ) === az_rollen( 'anna' ), 'Anna (Vorstand, Trainer): editor + author, ohne Standardrolle' );
az_pruefen( array( 'author' ) === az_rollen( 'ben' ), 'Ben (Trainer): author' );
az_pruefen( array( 'subscriber' ) === az_rollen( 'carl' ), 'Carl ohne Gruppe: Standardrolle' );
az_pruefen( array( 'administrator' ) === az_rollen( 'dora' ), 'Dora (Administratorin im Vorstand) bleibt unverändert' );
az_pruefen( array( 'contributor' ) === az_rollen( 'emil' ), 'Emil ohne Gruppe mit eigener Rolle: keine Standardrolle ergänzt' );
az_pruefen( array( 'author', 'contributor' ) === az_rollen( 'fritz' ), 'Fritz (Trainer): author statt Standardrolle, eigene Rolle bleibt' );

$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && (int) $zeile->unveraendert === $e['unveraendert'] && $e['unveraendert'] > 0, 'Protokoll speichert die Zahl der unveränderten Benutzer (' . $e['unveraendert'] . ')' );

$e = az_sync();
az_pruefen( 0 === $e['aktualisiert'] && 6 === $e['unveraendert'], 'Zweiter Lauf ändert nichts' );

// Hinweis auf verwaltete Rollen im Profil und in der Benutzerliste.
$profilfelder = Plugin::instanz()->profilfelder;
az_pruefen( array( 'editor', 'author', 'subscriber' ) === Plugin::instanz()->einstellungen->verwaltete_rollen(), 'Verwaltet: zugeordnete Rollen und Standardrolle' );
$v = $profilfelder->verwaltete_rollen( az_wp_benutzer( 'fritz' ) );
az_pruefen( array( 'author' ) === $v['zuordnung'], 'Fritz: author per Zuordnung, contributor nicht verwaltet' );
ob_start();
$profilfelder->anzeigen( az_wp_benutzer( 'fritz' ) );
$profil = (string) ob_get_clean();
az_pruefen( str_contains( $profil, 'Verwaltete Rollen' ) && str_contains( $profil, 'in der Rollenauswahl sind sie deshalb gesperrt' ), 'Profil: Hinweis auf verwaltete Rollen' );
$spalte = $profilfelder->spalte_inhalt( '', Profilfelder::SPALTE, az_wp_benutzer( 'fritz' )->ID );
az_pruefen( str_contains( $spalte, 'verknüpft' ) && str_contains( $spalte, 'Rollen per Zuordnung' ), 'Benutzerliste: verknüpft, Rollen per Zuordnung' );
az_pruefen( isset( $profilfelder->spalte_anmelden( array() )[ Profilfelder::SPALTE ] ) && 'x' === $profilfelder->spalte_inhalt( 'x', 'andere', 1 ), 'Spalte angemeldet, fremde Spalten unverändert' );

// Verwaltete Rollen sind im Profil gesperrt: Anzeige (Skript für Members) und Schutz beim Speichern.
$fritz = az_wp_benutzer( 'fritz' );
az_pruefen( array( 'editor', 'author', 'subscriber' ) === $profilfelder->gesperrte_rollen( $fritz ), 'Gesperrt: zugeordnete Rollen und Standardrolle' );
az_pruefen( str_contains( $profil, 'members_user_roles[]' ) && str_contains( $profil, '["editor","author","subscriber"]' ), 'Profil: Skript sperrt die Checkboxen' );

/**
 * Simuliert das Speichern eines Profils, bei dem Members bzw. der Kern die Rollen setzt (mit demselben, danach
 * veralteten Objekt wie Members).
 *
 * @param WP_User  $benutzer Benutzer.
 * @param string[] $rollen   Rollen nach dem Formular.
 * @return string[] Rollen nach dem Speichern.
 */
function az_profil_speichern( WP_User $benutzer, array $rollen ): array {
	$benutzer->set_role( '' );
	foreach ( $rollen as $rolle ) {
		$benutzer->add_role( $rolle );
	}
	return az_rollen( 'fritz' );
}
$vorher = $fritz->roles;
sort( $vorher );
az_pruefen( array( 'author', 'contributor' ) === $vorher, 'Fritz vorher: author (Zuordnung) und contributor (von Hand)' );
az_pruefen( array( 'author', 'contributor' ) === az_profil_speichern( $fritz, array( 'contributor', 'editor' ) ), 'Speichern: author bleibt, editor wird nicht vergeben' );
az_pruefen( array( 'author' ) === az_profil_speichern( az_wp_benutzer( 'fritz' ), array( 'author' ) ), 'Nicht verwaltete Rolle (contributor) lässt sich entziehen' );
az_pruefen( array( 'author', 'contributor' ) === az_profil_speichern( az_wp_benutzer( 'fritz' ), array( 'author', 'contributor' ) ), 'Nicht verwaltete Rolle lässt sich vergeben' );

// Auch Massenaktionen und Code (set_role(), remove_role()) ändern gesperrte Rollen nicht.
az_wp_benutzer( 'fritz' )->remove_role( 'author' );
az_pruefen( array( 'author', 'contributor' ) === az_rollen( 'fritz' ), 'remove_role() aus Code: author bleibt' );
az_wp_benutzer( 'fritz' )->set_role( 'editor' );
az_pruefen( array( 'author' ) === az_rollen( 'fritz' ), 'Massenaktion „Rolle ändern in editor“: author bleibt, editor nicht vergeben' );
$bulk = new WP_User( az_wp_benutzer( 'fritz' )->ID );
$bulk->add_role( 'contributor' );
$bulk->remove_role( 'author' );
az_pruefen( array( 'author', 'contributor' ) === az_rollen( 'fritz' ), 'Veraltetes Objekt (Members-Schleife) überschreibt den Schutz nicht' );

// Ausweg für Code: Rollenschutz::frei() und Filter hbaes_entrasync_rollenschutz.
Rollenschutz::frei( static fn() => az_wp_benutzer( 'fritz' )->add_role( 'editor' ) );
az_pruefen( in_array( 'editor', az_rollen( 'fritz' ), true ), 'Rollenschutz::frei() lässt die Änderung zu' );
Rollenschutz::frei( static fn() => az_wp_benutzer( 'fritz' )->remove_role( 'editor' ) );
add_filter( 'hbaes_entrasync_rollenschutz', '__return_false' );
az_wp_benutzer( 'fritz' )->remove_role( 'author' );
remove_filter( 'hbaes_entrasync_rollenschutz', '__return_false' );
az_pruefen( array( 'contributor' ) === az_rollen( 'fritz' ), 'Filter hbaes_entrasync_rollenschutz schaltet den Schutz ab' );
Rollenschutz::frei( static fn() => az_wp_benutzer( 'fritz' )->add_role( 'author' ) );

// Administratoren, Deaktivierte und Unverknüpfte sind ausgenommen.
$admin_test = az_wp_benutzer( 'fritz' );
$admin_test->add_role( 'administrator' );
az_pruefen( array() === $profilfelder->gesperrte_rollen( get_userdata( $admin_test->ID ) ), 'Administratoren: keine gesperrten Rollen' );
get_userdata( $admin_test->ID )->remove_role( 'administrator' );
az_pruefen( array( 'author', 'contributor' ) === az_rollen( 'fritz' ), 'Administrator-Rolle lässt sich vergeben und entziehen' );
$carl = az_wp_benutzer( 'carl' );
update_user_meta( $carl->ID, Synchronisierung::META_DEAKTIVIERT, 1 );
az_wp_benutzer( 'carl' )->remove_role( 'subscriber' );
az_pruefen( array() === az_rollen( 'carl' ), 'Deaktivierte: kein Schutz' );
Rollenschutz::frei( static fn() => az_wp_benutzer( 'carl' )->add_role( 'subscriber' ) );
delete_user_meta( $carl->ID, Synchronisierung::META_DEAKTIVIERT );

// Austritte.
$GLOBALS['az_gruppen']['aztest-g-vorstand']['mitglieder'] = array( 'aztest-dora' );
$GLOBALS['az_gruppen']['aztest-g-trainer']['mitglieder']  = array( 'aztest-anna', 'aztest-fritz' );
$e = az_sync();
az_pruefen( array( 'author' ) === az_rollen( 'anna' ), 'Anna verlässt den Vorstand: editor entzogen' );
az_pruefen( array( 'subscriber' ) === az_rollen( 'ben' ), 'Ben verlässt Trainer: author entzogen, Standardrolle' );
az_pruefen( 2 === $e['aktualisiert'], 'Zwei Benutzer aktualisiert' );
$details = implode( "\n", $e['details'] );
az_pruefen( str_contains( $details, 'Rollen entzogen (2): aztest_anna@example.test: editor; aztest_ben@example.test: author' ), 'Details: wem welche Rolle entzogen wurde' );
az_pruefen( str_contains( $details, 'Aktualisiert (2): aztest_anna@example.test (Rollen); aztest_ben@example.test (Rollen)' ), 'Details: aktualisierte Benutzer mit Grund' );
az_pruefen( str_contains( $details, 'Standardrolle ergänzt (1): aztest_ben@example.test: subscriber' ) || str_contains( $details, 'Rollen zugewiesen (1): aztest_ben@example.test: subscriber' ), 'Details: Ben bekommt die Standardrolle' );
$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && str_contains( (string) $zeile->meldung, 'Rollen entzogen (2): aztest_anna@example.test: editor' ), 'Protokoll speichert die Details' );

// Einzelabgleich bei der Anmeldung.
$GLOBALS['az_gruppen']['aztest-g-vorstand']['mitglieder'][] = 'aztest-ben';
$aktion = $sync->benutzer_aktualisieren( az_wp_benutzer( 'ben' ), 'test' );
az_pruefen( 'aktualisiert' === $aktion && array( 'editor' ) === az_rollen( 'ben' ), 'Einzelabgleich: Ben im Vorstand wird editor' );
$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && str_contains( (string) $zeile->meldung, 'Rollen zugewiesen (1): aztest_ben@example.test: editor' ) && str_contains( (string) $zeile->meldung, 'Rollen entzogen (1): aztest_ben@example.test: subscriber' ), 'Einzelabgleich: Details im Protokoll' );

// Formatierung: höchstens MAX_DETAILS Einträge je Zeile, Duplikate nur einmal, feste Reihenfolge zuerst.
$viele  = array_map( static fn( int $i ): string => 'b' . $i, range( 1, Synchronisierung::MAX_DETAILS + 5 ) );
$zeilen = Synchronisierung::details_formatieren(
	array(
		'Extra'    => array( 'x', 'x' ),
		'Angelegt' => $viele,
	),
	array( 'Angelegt' )
);
az_pruefen( 2 === count( $zeilen ) && str_starts_with( $zeilen[0], 'Angelegt (' . ( Synchronisierung::MAX_DETAILS + 5 ) . '): b1; b2' ) && str_ends_with( $zeilen[0], ' … und 5 weitere' ) && 'Extra (1): x' === $zeilen[1], 'Details: gekürzt, ohne Duplikate, Reihenfolge' );
$lang = \Hbaes\EntraSync\Protokoll::meldung( array( 'details' => array( str_repeat( 'ä', 40000 ) ) ) );
az_pruefen( strlen( $lang ) <= \Hbaes\EntraSync\Protokoll::MAX_MELDUNG_BYTES && str_ends_with( $lang, '(gekürzt)' ) && mb_check_encoding( $lang, 'UTF-8' ), 'Meldung wird auf MAX_MELDUNG_BYTES gekürzt (gültiges UTF-8)' );

// Mitglieder einer Gruppe nicht lesbar: Rollen werden nicht entzogen.
$GLOBALS['az_einstellungen']['rollenzuordnung'][]         = array(
	'gruppe' => 'aztest-g-fehlt',
	'rolle'  => 'author',
);
$GLOBALS['az_fehler']['#/groups/aztest-g-fehlt/#']        = 404;
$GLOBALS['az_gruppen']['aztest-g-vorstand']['mitglieder'] = array( 'aztest-dora' );
$e = az_sync();
az_pruefen( 'teilweise' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'Rollenzuordnung: Graph-Fehler 404' ), 'Gruppe nicht lesbar: Status teilweise mit Meldung' );
az_pruefen( array( 'editor' ) === az_rollen( 'ben' ), 'Gruppe nicht lesbar: Ben behält editor (nichts entzogen)' );
array_pop( $GLOBALS['az_einstellungen']['rollenzuordnung'] );
$GLOBALS['az_fehler'] = array();

// Nur Gruppenabgleich: wendet die Rollenzuordnung an, auch wenn „Gruppen als Rollen“ aus ist.
$e = $sync->gruppen_ausfuehren( 'test' );
az_pruefen( 'erfolg' === $e['status'] && ! empty( $e['nur_gruppen'] ), 'Nur Gruppenabgleich mit Rollenzuordnung: erfolg' );
az_pruefen( array( 'subscriber' ) === az_rollen( 'ben' ), 'Nur Gruppenabgleich entzieht Ben editor' );

$GLOBALS['az_einstellungen']['rollenzuordnung'] = array();
$e = $sync->gruppen_ausfuehren( 'test' );
az_pruefen( 'fehler' === $e['status'], 'Nur Gruppenabgleich ohne Gruppen als Rollen und ohne Zuordnung: fehler' );

// Ohne Zuordnung bleibt alles, wie es ist (nur fehlende Standardrolle ergänzen).
$e = az_sync();
az_pruefen( array( 'author' ) === az_rollen( 'anna' ) && array( 'author', 'contributor' ) === az_rollen( 'fritz' ), 'Ohne Zuordnung: vorhandene Rollen bleiben' );
