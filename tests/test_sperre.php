<?php
/**
 * Sperre deaktivierter Benutzer (Anwendungspasswörter, Deinstallation) und Löschfrist aus der Einstellung.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$plugin = Plugin::instanz();
$sync   = $plugin->synchronisierung;

$GLOBALS['az_einstellungen']['gruppen_als_rollen']     = false;
$GLOBALS['az_einstellungen']['profilfoto_uebernehmen'] = false;

/**
 * Legt einen verknüpften Testbenutzer an, optional deaktiviert.
 *
 * @param string $kurz        Kurzname.
 * @param string $passwort    Passwort.
 * @param bool   $deaktiviert Als deaktiviert markieren.
 * @return int Benutzer-ID.
 */
function az_verknuepft( string $kurz, string $passwort, bool $deaktiviert ): int {
	$id = wp_insert_user(
		array(
			'user_login' => 'aztest_' . $kurz,
			'user_pass'  => $passwort,
			'user_email' => 'aztest_' . $kurz . '@example.test',
			'role'       => $deaktiviert ? '' : 'subscriber',
		)
	);
	update_user_meta( $id, Synchronisierung::META_OBJEKT_ID, 'aztest-' . $kurz );
	if ( $deaktiviert ) {
		update_user_meta( $id, Synchronisierung::META_DEAKTIVIERT, 1 );
		update_user_meta( $id, Synchronisierung::META_DEAKTIVIERT_SEIT, time() );
	}
	return $id;
}

// --- Anwendungspasswörter --------------------------------------------------------------------------------------

$karl_id          = az_verknuepft( 'karl', 'AZTEST-Passwort-1', true );
$lena_id          = az_verknuepft( 'lena', 'AZTEST-Passwort-2', false );
list( $karl_app ) = WP_Application_Passwords::create_new_application_password( $karl_id, array( 'name' => 'AZTEST' ) );
list( $lena_app ) = WP_Application_Passwords::create_new_application_password( $lena_id, array( 'name' => 'AZTEST' ) );

add_filter( 'application_password_is_api_request', '__return_true' );
$ergebnis = wp_authenticate_application_password( null, 'aztest_karl', $karl_app );
az_pruefen( is_wp_error( $ergebnis ) && in_array( 'hbaes_entrasync_deaktiviert', $ergebnis->get_error_codes(), true ), 'Deaktivierter Benutzer: Anwendungspasswort abgewiesen' );
$ergebnis = wp_authenticate_application_password( null, 'aztest_lena', $lena_app );
az_pruefen( $ergebnis instanceof WP_User && $lena_id === $ergebnis->ID, 'Aktiver Benutzer: Anwendungspasswort funktioniert' );
remove_filter( 'application_password_is_api_request', '__return_true' );

$ergebnis = wp_authenticate( 'aztest_karl', 'AZTEST-Passwort-1' );
az_pruefen( is_wp_error( $ergebnis ) && 'hbaes_entrasync_deaktiviert' === $ergebnis->get_error_code(), 'Deaktivierter Benutzer: Passwortanmeldung abgewiesen' );

// --- Sperre bei der Deinstallation ------------------------------------------------------------------------------

WP_Session_Tokens::get_instance( $karl_id )->create( time() + HOUR_IN_SECONDS );
$gesperrt = $sync->deaktivierte_sperren();
clean_user_cache( $karl_id );
clean_user_cache( $lena_id );
$karl = get_userdata( $karl_id );
$lena = get_userdata( $lena_id );

az_pruefen( array( 'aztest_karl' ) === $gesperrt, 'Nur der deaktivierte Karl wird gesperrt' );
az_pruefen( Synchronisierung::gesperrte_email( $karl_id ) === $karl->user_email && is_email( $karl->user_email ), 'Karl: unbrauchbare, aber gültige E-Mail-Adresse' );
az_pruefen( ! wp_check_password( 'AZTEST-Passwort-1', $karl->user_pass, $karl_id ), 'Karl: altes Passwort gilt nicht mehr' );
az_pruefen( '' === $karl->user_activation_key, 'Karl: kein Schlüssel für „Passwort vergessen“' );
az_pruefen( array() === WP_Session_Tokens::get_instance( $karl_id )->get_all(), 'Karl: keine Sitzungen' );
az_pruefen( array() === WP_Application_Passwords::get_user_application_passwords( $karl_id ), 'Karl: keine Anwendungspasswörter' );
az_pruefen( 'aztest_lena@example.test' === $lena->user_email && wp_check_password( 'AZTEST-Passwort-2', $lena->user_pass, $lena_id ), 'Lena (aktiv) bleibt unverändert' );
az_pruefen( 1 === count( WP_Application_Passwords::get_user_application_passwords( $lena_id ) ), 'Lena behält ihr Anwendungspasswort' );
az_pruefen( false === get_user_by( 'email', 'aztest_karl@example.test' ), '„Passwort vergessen“ findet Karl über die alte Adresse nicht mehr' );
az_pruefen(
	'aztest-karl' === get_user_meta( $karl_id, Synchronisierung::META_GESPERRT_OBJEKT_ID, true ) && 'aztest_karl@example.test' === get_user_meta( $karl_id, Synchronisierung::META_GESPERRT_EMAIL, true ),
	'Karl: Spur (Objekt-ID, Original-E-Mail) für eine Neuinstallation'
);
az_pruefen( '' === get_user_meta( $lena_id, Synchronisierung::META_GESPERRT_OBJEKT_ID, true ), 'Lena: keine Spur' );

// --- Neuinstallation: gesperrte Benutzer wiederherstellen ------------------------------------------------------

/**
 * Entfernt bei einem Testbenutzer die Metas, die die Deinstallation löscht (nur für diesen Benutzer).
 *
 * @param int $id Benutzer-ID.
 * @return void
 */
function az_deinstallation_simulieren( int $id ): void {
	foreach ( array( Synchronisierung::META_OBJEKT_ID, Synchronisierung::META_DEAKTIVIERT, Synchronisierung::META_DEAKTIVIERT_SEIT, Synchronisierung::META_ROLLEN ) as $schluessel ) {
		delete_user_meta( $id, $schluessel );
	}
	clean_user_cache( $id );
}

az_deinstallation_simulieren( $karl_id );
az_pruefen( isset( Synchronisierung::gesperrte()[ $karl_id ] ) && isset( Synchronisierung::gesperrte( 'aztest-karl' )[ $karl_id ] ), 'Karl steht in der Liste der Gesperrten' );

// Karl ist in Entra ID weiterhin gesperrt: wieder verknüpft, aber deaktiviert, E-Mail zurück, kein Duplikat.
$karl_entra                   = az_entra_benutzer( 'karl' );
$karl_entra['accountEnabled'] = false;
$GLOBALS['az_entra']          = array( $karl_entra, az_entra_benutzer( 'lena' ) );
$e                            = az_sync( true );
az_pruefen( str_contains( implode( ' ', $e['details'] ), 'Wiederhergestellt (1): aztest_karl' ) && '' === get_user_meta( $karl_id, Synchronisierung::META_OBJEKT_ID, true ), 'Probelauf: Wiederherstellung nur angekündigt' );
$e    = az_sync();
$karl = get_userdata( $karl_id );
az_pruefen( 'aztest-karl' === get_user_meta( $karl_id, Synchronisierung::META_OBJEKT_ID, true ) && Synchronisierung::ist_deaktiviert( $karl_id ), 'In Entra ID gesperrt: wieder verknüpft, bleibt deaktiviert' );
az_pruefen( 'aztest_karl@example.test' === $karl->user_email && 0 === $e['angelegt'], 'Original-E-Mail zurück, kein zweites Konto' );
az_pruefen( array() === Synchronisierung::gesperrte() || ! isset( Synchronisierung::gesperrte()[ $karl_id ] ), 'Spur entfernt' );
az_pruefen( str_contains( implode( ' ', $e['details'] ), 'Wiederhergestellt (1): aztest_karl' ), 'Protokoll: Wiederhergestellt' );
$ergebnis = wp_authenticate( 'aztest_karl', 'AZTEST-Passwort-1' );
az_pruefen( is_wp_error( $ergebnis ), 'Weiterhin keine Anmeldung möglich' );

// Erneut gesperrt (Deinstallation), dann in Entra ID aktiv: Abgleich reaktiviert mit den gemerkten Rollen.
update_user_meta( $karl_id, Synchronisierung::META_ROLLEN, array( 'author' ) );
$sync->deaktivierte_sperren();
az_deinstallation_simulieren( $karl_id );
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'karl' ), az_entra_benutzer( 'lena' ) );
$e                   = az_sync();
$karl                = get_userdata( $karl_id );
az_pruefen( 1 === $e['reaktiviert'] && ! Synchronisierung::ist_deaktiviert( $karl_id ) && in_array( 'author', $karl->roles, true ), 'In Entra ID aktiv: reaktiviert mit gemerkter Rolle' );
az_pruefen( 'aztest_karl@example.test' === $karl->user_email && 0 === $e['angelegt'], 'Reaktiviert: E-Mail zurück, kein Duplikat' );

// Von Hand (WP-CLI entrasync gesperrte): wiederherstellen ohne Abgleich.
update_user_meta( $karl_id, Synchronisierung::META_DEAKTIVIERT, 1 );
$sync->deaktivierte_sperren();
az_deinstallation_simulieren( $karl_id );
az_pruefen( $sync->wiederherstellen( get_userdata( $karl_id ) ) && Synchronisierung::ist_deaktiviert( $karl_id ) && 'aztest-karl' === get_user_meta( $karl_id, Synchronisierung::META_OBJEKT_ID, true ), 'Von Hand wiederhergestellt: verknüpft und deaktiviert' );
az_pruefen( ! $sync->wiederherstellen( get_userdata( $karl_id ) ), 'Zweites Wiederherstellen: nichts zu tun' );

// --- Löschfrist aus der Einstellung -----------------------------------------------------------------------------

$bereinigt = static function ( $wert ): int {
	$e = Plugin::instanz()->einstellungen->bereinigen(
		array(
			'_tab'             => 'synchronisierung',
			'loeschfrist_tage' => $wert,
		)
	);
	return (int) $e['loeschfrist_tage'];
};
az_pruefen( 1 === $bereinigt( '0' ) && 365 === $bereinigt( '999' ) && 30 === $bereinigt( '' ) && 14 === $bereinigt( '14' ), 'Löschfrist wird auf 1–365 Tage begrenzt, leer = 30' );

$GLOBALS['az_einstellungen']['deaktivierte_loeschen'] = true;
$GLOBALS['az_einstellungen']['loeschfrist_tage']      = 10;
$GLOBALS['az_einstellungen']['fehlende_deaktivieren'] = false;
$max_id  = az_verknuepft( 'max', wp_generate_password(), true );
$nina_id = az_verknuepft( 'nina', wp_generate_password(), true );
update_user_meta( $max_id, Synchronisierung::META_DEAKTIVIERT_SEIT, time() - 11 * DAY_IN_SECONDS );
update_user_meta( $nina_id, Synchronisierung::META_DEAKTIVIERT_SEIT, time() - 9 * DAY_IN_SECONDS );
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'lena' ) );

az_pruefen( 10 * DAY_IN_SECONDS === $sync->aktuelle_loeschfrist(), 'Löschfrist kommt aus der Einstellung (10 Tage)' );
$e = az_sync();
az_pruefen( false === get_userdata( $max_id ) && false !== get_userdata( $nina_id ), 'Nach 11 Tagen gelöscht, nach 9 Tagen nicht' );
az_pruefen( str_contains( implode( ' ', $e['hinweise'] ), 'seit mindestens 10 Tagen' ), 'Hinweis nennt die eingestellte Frist' );

add_filter( 'hbaes_entrasync_loeschfrist', static fn( int $sekunden ): int => $sekunden - 2 * DAY_IN_SECONDS );
az_pruefen( 8 * DAY_IN_SECONDS === $sync->aktuelle_loeschfrist(), 'Filter bekommt die eingestellte Frist und kann sie ändern' );
$e = az_sync();
az_pruefen( false === get_userdata( $nina_id ), 'Mit Filter (8 Tage): Nina nach 9 Tagen gelöscht' );
