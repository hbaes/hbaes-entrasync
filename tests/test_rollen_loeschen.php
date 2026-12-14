<?php
/**
 * Hauptrolle ergänzen (verknüpfte Benutzer ohne Rolle) und deaktivierte Benutzer ohne Inhalte löschen.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Protokoll;
use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$GLOBALS['az_einstellungen']['gruppen_als_rollen']     = false;
$GLOBALS['az_einstellungen']['profilfoto_uebernehmen'] = false;

/**
 * Legt einen verknüpften Testbenutzer an.
 *
 * @param string $kurz  Kurzname.
 * @param string $rolle Rolle ('' = keine).
 * @return int Benutzer-ID.
 */
function az_verknuepft( string $kurz, string $rolle ): int {
	$id = wp_insert_user(
		array(
			'user_login' => 'aztest_' . $kurz,
			'user_pass'  => wp_generate_password(),
			'user_email' => 'aztest_' . $kurz . '@example.test',
			'first_name' => ucfirst( $kurz ),
			'last_name'  => 'Test',
			'role'       => $rolle,
		)
	);
	update_user_meta( $id, Synchronisierung::META_OBJEKT_ID, 'aztest-' . $kurz );
	return $id;
}

az_pruefen( Protokoll::SCHEMA_VERSION === (int) get_option( Protokoll::OPTION_SCHEMA ), 'Schema-Version ' . Protokoll::SCHEMA_VERSION . ' installiert' );

// --- Hauptrolle ergänzen ----------------------------------------------------------------------------------------

add_role( 'azure_aztestrolle', 'Azure: Testrolle', array() );
$eva_id  = az_verknuepft( 'eva', '' );
$finn_id = az_verknuepft( 'finn', 'azure_aztestrolle' );
$gina_id = az_verknuepft( 'gina', 'author' );
foreach ( array( 'eva', 'finn', 'gina' ) as $kurz ) {
	$GLOBALS['az_entra'][] = az_entra_benutzer( $kurz, array( 'displayName' => '' ) );
}
// Anzeigename leer = wird nicht geändert, damit nur die Rolle als Änderung zählt.
foreach ( array( $eva_id, $finn_id, $gina_id ) as $id ) {
	wp_update_user(
		array(
			'ID'           => $id,
			'display_name' => 'unverändert',
		)
	);
}

$e = az_sync( true );
az_pruefen( 2 === $e['aktualisiert'] && 1 === $e['unveraendert'], 'Probelauf: 2 Benutzer ohne Hauptrolle würden aktualisiert' );
az_pruefen( array() === az_wp_benutzer( 'eva' )->roles, 'Probelauf ändert keine Rolle' );

$e = az_sync();
az_pruefen( 2 === $e['aktualisiert'] && 1 === $e['unveraendert'], 'Abgleich: 2 aktualisiert, 1 unverändert' );
az_pruefen( str_contains( implode( ' ', $e['hinweise'] ), '2 ohne Rolle bekamen die Standardrolle' ), 'Hinweis nennt die ergänzten Rollen' );
az_pruefen( array( 'subscriber' ) === array_values( az_wp_benutzer( 'eva' )->roles ), 'Eva ohne Rolle bekommt die Standardrolle' );
$finn = az_wp_benutzer( 'finn' );
az_pruefen( in_array( 'subscriber', $finn->roles, true ) && in_array( 'azure_aztestrolle', $finn->roles, true ), 'Finn mit nur Azure-Rolle bekommt die Standardrolle zusätzlich' );
az_pruefen( array( 'author' ) === array_values( az_wp_benutzer( 'gina' )->roles ), 'Gina behält ihre Rolle author' );

$e = az_sync();
az_pruefen( 0 === $e['aktualisiert'] && 3 === $e['unveraendert'], 'Zweiter Lauf ändert nichts' );

// Einzelabgleich bei der Anmeldung.
az_wp_benutzer( 'eva' )->set_role( '' );
$aktion = Plugin::instanz()->synchronisierung->benutzer_aktualisieren( az_wp_benutzer( 'eva' ), 'test' );
az_pruefen( 'aktualisiert' === $aktion && array( 'subscriber' ) === array_values( az_wp_benutzer( 'eva' )->roles ), 'Einzelabgleich ergänzt die Standardrolle' );

// Unverknüpfte Benutzer ohne Rolle bleiben unberührt.
$hans_id = wp_insert_user(
	array(
		'user_login' => 'aztest_hans',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'aztest_hans@example.test',
		'role'       => '',
	)
);
az_sync();
az_pruefen( array() === az_wp_benutzer( 'hans' )->roles, 'Unverknüpfter Benutzer ohne Rolle bleibt ohne Rolle' );

// --- Deaktivierte Benutzer ohne Inhalte löschen -----------------------------------------------------------------

// Eva: ohne Inhalte. Finn: mit Beitrag (Entwurf). Gina: mit Kommentar. Alle drei in Entra ID deaktiviert.
$beitrag_id          = wp_insert_post(
	array(
		'post_title'  => 'AZTEST-Entwurf',
		'post_status' => 'draft',
		'post_author' => $finn_id,
	)
);
$kommentar_id        = wp_insert_comment(
	array(
		'comment_post_ID' => $beitrag_id,
		'comment_content' => 'AZTEST-Kommentar',
		'user_id'         => $gina_id,
	)
);
$GLOBALS['az_entra'] = array(
	az_entra_benutzer( 'eva', array( 'accountEnabled' => false ) ),
	az_entra_benutzer( 'finn', array( 'accountEnabled' => false ) ),
	az_entra_benutzer( 'gina', array( 'accountEnabled' => false ) ),
);

// Option aus: nur deaktivieren.
$e = az_sync();
az_pruefen( 3 === $e['deaktiviert'] && 0 === $e['geloescht'], 'Option aus: 3 deaktiviert, keiner gelöscht' );
az_pruefen( false !== az_wp_benutzer( 'eva' ), 'Option aus: Eva bleibt bestehen' );

$seit = (int) get_user_meta( $eva_id, Synchronisierung::META_DEAKTIVIERT_SEIT, true );
az_pruefen( abs( time() - $seit ) < 60, 'Deaktivieren speichert den Zeitpunkt' );

/**
 * Verlegt den Zeitpunkt der Deaktivierung in die Vergangenheit.
 *
 * @param int $id   Benutzer-ID.
 * @param int $tage Tage zurück.
 * @return void
 */
function az_zurueckdatieren( int $id, int $tage ): void {
	update_user_meta( $id, Synchronisierung::META_DEAKTIVIERT_SEIT, time() - $tage * DAY_IN_SECONDS );
}

$GLOBALS['az_einstellungen']['deaktivierte_loeschen'] = true;

// Frist noch nicht abgelaufen.
az_zurueckdatieren( $eva_id, 29 );
$e = az_sync();
az_pruefen( 0 === $e['geloescht'] && false !== get_userdata( $eva_id ), 'Nach 29 Tagen wird noch nicht gelöscht' );

// Frist abgelaufen.
foreach ( array( $eva_id, $finn_id, $gina_id ) as $id ) {
	az_zurueckdatieren( $id, 31 );
}
$e = az_sync( true );
az_pruefen( 1 === $e['geloescht'] && str_contains( implode( ' ', $e['hinweise'] ), 'aztest_eva' ), 'Probelauf: Eva würde nach 31 Tagen gelöscht' );
az_pruefen( false !== az_wp_benutzer( 'eva' ), 'Probelauf löscht nichts' );

$e = az_sync();
az_pruefen( 1 === $e['geloescht'], 'Abgleich: ein Benutzer gelöscht' );
az_pruefen( str_contains( implode( ' ', $e['hinweise'] ), 'seit mindestens 30 Tagen' ), 'Hinweis nennt die Frist' );
az_pruefen( false === get_userdata( $eva_id ), 'Eva ohne Inhalte gelöscht' );
az_pruefen( false !== get_userdata( $finn_id ), 'Finn mit Entwurf bleibt bestehen' );
az_pruefen( false !== get_userdata( $gina_id ), 'Gina mit Kommentar bleibt bestehen' );
az_pruefen( false !== get_userdata( $hans_id ), 'Unverknüpfter Benutzer ohne Rolle bleibt bestehen' );

$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && 1 === (int) $zeile->geloescht, 'Protokoll speichert die Zahl der gelöschten Benutzer' );

// Altbestand: deaktiviert ohne Zeitpunkt (vor 1.2.0). Die Frist beginnt beim ersten Lauf, gelöscht wird nicht.
$ida_id = az_verknuepft( 'ida', '' );
update_user_meta( $ida_id, Synchronisierung::META_DEAKTIVIERT, 1 );
$e = az_sync( true );
az_pruefen( 0 === $e['geloescht'] && '' === get_user_meta( $ida_id, Synchronisierung::META_DEAKTIVIERT_SEIT, true ), 'Probelauf: Altbestand ohne Zeitpunkt bleibt unverändert' );
$e    = az_sync();
$seit = (int) get_user_meta( $ida_id, Synchronisierung::META_DEAKTIVIERT_SEIT, true );
az_pruefen( 0 === $e['geloescht'] && false !== get_userdata( $ida_id ) && abs( time() - $seit ) < 60, 'Altbestand bekommt den Zeitpunkt und bleibt bestehen' );

// Reaktivieren löscht den Zeitpunkt. Aktive Benutzer ohne Inhalte werden nie gelöscht.
wp_delete_comment( $kommentar_id, true );
$GLOBALS['az_entra'][2] = az_entra_benutzer( 'gina' );
$e                      = az_sync();
az_pruefen( 1 === $e['reaktiviert'] && 0 === $e['geloescht'] && false !== get_userdata( $gina_id ), 'Reaktivierte Gina ohne Inhalte bleibt bestehen' );
az_pruefen( '' === get_user_meta( $gina_id, Synchronisierung::META_DEAKTIVIERT_SEIT, true ), 'Reaktivieren löscht den Zeitpunkt' );

// Erneut deaktiviert: Die Frist beginnt neu.
$GLOBALS['az_entra'][2] = az_entra_benutzer( 'gina', array( 'accountEnabled' => false ) );
$e                      = az_sync();
az_pruefen( 1 === $e['deaktiviert'] && 0 === $e['geloescht'], 'Erneut deaktivierte Gina wird nicht sofort gelöscht' );

// Filter kann das Löschen verhindern.
az_zurueckdatieren( $gina_id, 31 );
add_filter( 'hbaes_azuresync_hat_inhalte', '__return_true' );
$e = az_sync();
remove_filter( 'hbaes_azuresync_hat_inhalte', '__return_true' );
az_pruefen( 0 === $e['geloescht'] && false !== get_userdata( $gina_id ), 'Filter hbaes_azuresync_hat_inhalte verhindert das Löschen' );

// Filter für die Frist.
az_zurueckdatieren( $gina_id, 5 );
add_filter( 'hbaes_azuresync_loeschfrist', static fn() => 3 * DAY_IN_SECONDS );
$e = az_sync();
az_pruefen( 1 === $e['geloescht'] && false === get_userdata( $gina_id ), 'Filter hbaes_azuresync_loeschfrist verkürzt die Frist' );

wp_delete_post( $beitrag_id, true );
