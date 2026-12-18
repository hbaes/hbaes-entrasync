<?php
/**
 * Button-Lauf im Hintergrund (Synchronisierung::hintergrund_*) und Sicherung des Entsperr-Skripts bei der
 * Deinstallation (Plugin::entsperren_sichern()).
 *
 * Das geplante Ereignis wird per Filter schedule_event auf morgen verschoben und sofort wieder entfernt, damit kein
 * echter WP-Cron-Lauf (mit echtem Graph) entsteht. Der Lauf selbst wird direkt aufgerufen.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

if ( Synchronisierung::hintergrund_laeuft() ) {
	echo 'Abbruch: Gerade läuft ein echter Button-Lauf im Hintergrund. Bitte gleich erneut starten.' . PHP_EOL;
	exit( 1 );
}

$az_benutzer = 987654; // Kein echtes Konto, nur Schlüssel für Merker und Ergebnis.
$az_args     = array( $az_benutzer, false, true );
$sync        = Plugin::instanz()->synchronisierung;

// Wartezeit: Der Button läuft per WP-Cron, dort wartet niemand.
az_pruefen( Synchronisierung::ADMIN_WARTEZEIT === Synchronisierung::wartezeit( 'admin' ), 'admin außerhalb von WP-Cron: kurze Wartezeit' );
add_filter( 'wp_doing_cron', '__return_true' );
az_pruefen( 60 === Synchronisierung::wartezeit( 'admin' ), 'admin im Hintergrund (WP-Cron): 60 s' );
az_pruefen( 0 === Synchronisierung::wartezeit( 'login' ), 'login bleibt auch in WP-Cron bei 0 s' );
remove_filter( 'wp_doing_cron', '__return_true' );

// Planen (Ereignis auf morgen verschieben, damit WP-Cron es nicht echt ausführt).
$az_verschieben = static function ( $ereignis ) {
	if ( is_object( $ereignis ) && Synchronisierung::HINTERGRUND_HOOK === $ereignis->hook ) {
		$ereignis->timestamp = time() + DAY_IN_SECONDS;
	}
	return $ereignis;
};
add_filter( 'schedule_event', $az_verschieben );
set_transient( Synchronisierung::ERGEBNIS_TRANSIENT . $az_benutzer, array( 'status' => 'alt' ), MINUTE_IN_SECONDS );

az_pruefen( true === $sync->hintergrund_starten( $az_benutzer, false, true ), 'Button-Lauf wird geplant' );
az_pruefen( false !== wp_next_scheduled( Synchronisierung::HINTERGRUND_HOOK, $az_args ), 'Cron-Ereignis mit Benutzer, Art und Probelauf' );
$merker = Synchronisierung::hintergrund_laeuft();
az_pruefen( is_array( $merker ) && $az_benutzer === $merker['benutzer'] && true === $merker['probelauf'] && false === $merker['nur_gruppen'], 'Merker mit Benutzer und Art gesetzt' );
az_pruefen( false === get_transient( Synchronisierung::ERGEBNIS_TRANSIENT . $az_benutzer ), 'Altes Ergebnis beim Start verworfen' );
az_pruefen( false === $sync->hintergrund_starten( $az_benutzer, true, false ), 'Zweiter Start, solange einer läuft: abgelehnt' );

wp_unschedule_hook( Synchronisierung::HINTERGRUND_HOOK );
remove_filter( 'schedule_event', $az_verschieben );

// Ausführen wie der Cron-Callback (Probelauf, gemocktes Entra ID).
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'hg_neu' ) );
$ergebnis            = $sync->hintergrund_ausfuehren( $az_benutzer, false, true );
$gespeichert         = get_transient( Synchronisierung::ERGEBNIS_TRANSIENT . $az_benutzer );
az_pruefen( 'erfolg' === $ergebnis['status'] && true === $ergebnis['probelauf'] && 1 === $ergebnis['angelegt'], 'Lauf: Probelauf mit einem neuen Benutzer' );
az_pruefen( false === az_wp_benutzer( 'hg_neu' ), 'Probelauf legt niemanden an' );
az_pruefen( is_array( $gespeichert ) && $gespeichert['angelegt'] === $ergebnis['angelegt'] && empty( $gespeichert['nur_gruppen'] ), 'Ergebnis für den Hinweis gespeichert' );
az_pruefen( null === Synchronisierung::hintergrund_laeuft(), 'Merker nach dem Lauf entfernt' );

$ergebnis = $sync->hintergrund_ausfuehren( $az_benutzer, true, true );
az_pruefen( true === $ergebnis['nur_gruppen'] && true === get_transient( Synchronisierung::ERGEBNIS_TRANSIENT . $az_benutzer )['nur_gruppen'], 'Nur Gruppen: Gruppenabgleich, Ergebnis gespeichert' );

// Merker wird auch bei einem Fehler entfernt.
set_transient( Synchronisierung::HINTERGRUND_MERKER, array( 'benutzer' => $az_benutzer ), MINUTE_IN_SECONDS );
$GLOBALS['az_http_code'] = 500;
$ergebnis                = $sync->hintergrund_ausfuehren( $az_benutzer, false, true );
$GLOBALS['az_http_code'] = 200;
az_pruefen( 'fehler' === $ergebnis['status'] && null === Synchronisierung::hintergrund_laeuft(), 'Graph-Fehler: Ergebnis fehler, Merker entfernt' );

delete_transient( Synchronisierung::ERGEBNIS_TRANSIENT . $az_benutzer );
// Die Läufe schreiben mit Auslöser admin ins Protokoll (Probeläufe dieses Tests), das Sicherheitsnetz kennt nur test.
global $wpdb;
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id > %d AND ausloeser = %s AND probelauf = 1', Plugin::instanz()->protokoll->tabelle(), $GLOBALS['az_start_log'], 'admin' ) );

// Entsperr-Skript sichern (lokale Dateien).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$basis  = wp_upload_dir( null, false );
$ordner = trailingslashit( $basis['basedir'] ) . Plugin::ENTSPERREN_ORDNER;
$vorher = is_dir( $ordner );
if ( ! Synchronisierung::gesperrte() ) {
	az_pruefen( '' === Plugin::instanz()->entsperren_sichern(), 'Ohne gesperrte Benutzer wird nichts kopiert' );
}
$id = wp_insert_user(
	array(
		'user_login' => 'aztest_hg_gesperrt',
		'user_email' => 'aztest_hg_gesperrt@example.test',
		'user_pass'  => wp_generate_password( 32 ),
		'role'       => '',
	)
);
update_user_meta( $id, Synchronisierung::META_GESPERRT_OBJEKT_ID, 'aztest-hg-gesperrt' );
$ziel = Plugin::instanz()->entsperren_sichern();
az_pruefen( $ordner . '/entsperren.php' === $ziel && is_file( $ziel ), 'Mit gesperrten Benutzern: Skript nach uploads kopiert' );
az_pruefen( is_file( $ziel ) && file_get_contents( $ziel ) === file_get_contents( dirname( __DIR__ ) . '/werkzeuge/entsperren.php' ), 'Kopie entspricht werkzeuge/entsperren.php' );
az_pruefen( is_file( $ordner . '/index.php' ) && str_contains( (string) file_get_contents( $ordner . '/.htaccess' ), 'Require all denied' ), 'Ordner geschützt (index.php, .htaccess)' );

// phpcs:enable

if ( ! $vorher ) {
	foreach ( array( 'entsperren.php', 'index.php', '.htaccess' ) as $datei ) {
		wp_delete_file( $ordner . '/' . $datei );
	}
	rmdir( $ordner ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
