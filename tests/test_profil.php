<?php
/**
 * Zusätzliche Profilfelder (Telefon, Position, Abteilung, Adresse, Manager) und Profilfoto als Avatar.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Profilfelder;
use Hbaes\AzureSync\Profilfoto;

require __DIR__ . '/bootstrap.php';

$foto   = Plugin::instanz()->profilfoto;
$felder = static fn( int $id, string $feld ): string => Profilfelder::wert( $id, $feld );
$basis  = trailingslashit( wp_get_upload_dir()['baseurl'] );

$anna_roh            = array(
	'jobTitle'       => 'Redakteurin',
	'department'     => 'Online',
	'businessPhones' => array( '+49 89 1234-0', '+49 89 1234-1' ),
	'mobilePhone'    => '+49 170 1234567',
	'streetAddress'  => 'Hauptstraße 1',
	'postalCode'     => '80331',
	'city'           => 'München',
	'state'          => 'Bayern',
	'country'        => 'Deutschland',
	'manager'        => array(
		'id'          => 'aztest-bert',
		'displayName' => 'Bert Test',
	),
);
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'anna', $anna_roh ), az_entra_benutzer( 'bert' ) );
$GLOBALS['az_fotos'] = array(
	'aztest-anna' => array(
		'etag'  => 'W/"aztest-1"',
		'daten' => az_testbild( 200 ),
	),
);

// Probelauf legt keine Dateien an.
az_sync( true );
az_pruefen( false === az_wp_benutzer( 'anna' ), 'Probelauf legt nichts an' );

// Anlegen übernimmt Felder und Foto.
$e    = az_sync();
$anna = az_wp_benutzer( 'anna' );
$bert = az_wp_benutzer( 'bert' );
az_pruefen( 2 === $e['angelegt'] && 'erfolg' === $e['status'], 'Anna und Bert angelegt' );
az_pruefen( 'Redakteurin' === $felder( $anna->ID, 'position' ) && 'Online' === $felder( $anna->ID, 'abteilung' ), 'Position und Abteilung übernommen' );
az_pruefen( '+49 89 1234-0, +49 89 1234-1' === $felder( $anna->ID, 'telefon' ), 'Mehrere Telefonnummern zusammengefasst' );
az_pruefen( '+49 170 1234567' === $felder( $anna->ID, 'mobiltelefon' ), 'Mobiltelefon übernommen' );
az_pruefen(
	'Hauptstraße 1' === $felder( $anna->ID, 'strasse' ) && '80331' === $felder( $anna->ID, 'plz' ) && 'München' === $felder( $anna->ID, 'ort' )
		&& 'Bayern' === $felder( $anna->ID, 'bundesland' ) && 'Deutschland' === $felder( $anna->ID, 'land' ),
	'Adresse übernommen'
);
az_pruefen( 'aztest-bert' === $felder( $anna->ID, 'manager_objekt_id' ) && 'Bert Test' === $felder( $anna->ID, 'manager_name' ), 'Manager übernommen' );
az_pruefen( Profilfelder::benutzer_zu_objekt_id( 'aztest-bert' )?->ID === $bert->ID, 'Manager-Objekt-ID führt zu Berts WP-Konto' );
az_pruefen( '' === $felder( $bert->ID, 'position' ) && '' === $foto->datei( $bert->ID ), 'Bert ohne Felder und ohne Foto (404)' );

$datei = $foto->datei( $anna->ID );
$pfad  = $foto->pfad( $datei );
$info  = $datei ? getimagesize( $pfad ) : false;
az_pruefen( '' !== $datei && file_exists( $pfad ), 'Foto gespeichert' );
az_pruefen( $info && Profilfoto::GROESSE === $info[0] && Profilfoto::GROESSE === $info[1], 'Foto auf 256×256 zugeschnitten' );
az_pruefen( (bool) preg_match( '#^hbaes-azuresync/fotos/' . $anna->ID . '-[A-Za-z0-9]{20}\.(jpg|webp|avif)$#', $datei ), 'Dateiname mit Zufallsteil' );
az_pruefen( 1 === count( glob( $foto->pfad( Profilfoto::ORDNER ) . '/' . $anna->ID . '-*' ) ), 'Nur eine Fotodatei (Original bei Formatwechsel entfernt)' );
az_pruefen( file_exists( $foto->pfad( Profilfoto::ORDNER . '/index.php' ) ), 'index.php gegen Verzeichnisauflistung' );
az_pruefen( get_avatar_url( $anna->ID ) === $basis . $datei, 'Avatar über Benutzer-ID' );
az_pruefen( get_avatar_url( 'aztest_anna@example.test' ) === $basis . $datei, 'Avatar über E-Mail' );
az_pruefen( ! str_contains( (string) get_avatar_url( $bert->ID ), 'hbaes-azuresync' ), 'Ohne Foto bleibt der Standard-Avatar' );

// Zweiter Lauf: ETag gleich → kein Download, nichts geändert.
$GLOBALS['az_anfragen'] = array();
$e                      = az_sync();
$downloads              = count( array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_ends_with( $u, '/photo/$value' ) ) );
az_pruefen( 0 === $downloads && 0 === $e['aktualisiert'] && 2 === $e['unveraendert'], 'Unverändertes Foto wird nicht erneut geladen' );

// Neues Foto (anderer ETag) ersetzt das alte.
$GLOBALS['az_fotos']['aztest-anna'] = array(
	'etag'  => 'W/"aztest-2"',
	'daten' => az_testbild( 50 ),
);
$e                                  = az_sync();
$neu                                = $foto->datei( $anna->ID );
az_pruefen( 1 === $e['aktualisiert'] && $neu !== $datei && file_exists( $foto->pfad( $neu ) ), 'Geändertes Foto übernommen' );
az_pruefen( ! file_exists( $pfad ), 'Altes Foto gelöscht' );

// Feld in Entra ID geleert → Meta gelöscht.
$GLOBALS['az_entra'][0] = az_entra_benutzer( 'anna', array( 'department' => null ) + $anna_roh );
$e                      = az_sync();
az_pruefen( 1 === $e['aktualisiert'] && '' === $felder( $anna->ID, 'abteilung' ), 'Geleerte Abteilung entfernt' );

// Probelauf zählt Änderungen, ändert aber nichts.
$GLOBALS['az_entra'][0] = az_entra_benutzer( 'anna', array( 'jobTitle' => 'Chefredakteurin' ) + $anna_roh );
$e                      = az_sync( true );
az_pruefen( 1 === $e['aktualisiert'] && 'Redakteurin' === $felder( $anna->ID, 'position' ), 'Probelauf ändert Position nicht' );

// Ungültige Bilddaten → Fehler beim Benutzer, Felder trotzdem gespeichert.
$GLOBALS['az_fotos']['aztest-anna'] = array(
	'etag'  => 'W/"aztest-3"',
	'daten' => 'kein Bild',
);
$e                                  = az_sync();
az_pruefen( 'teilweise' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'Profilfoto' ), 'Ungültiges Foto wird gemeldet' );
az_pruefen( 'Chefredakteurin' === $felder( $anna->ID, 'position' ), 'Felder trotz Fotofehler gespeichert' );
az_pruefen( $foto->datei( $anna->ID ) === $neu, 'Vorheriges Foto bleibt bei Fehler erhalten' );

// Option aus: keine Foto-Abfragen, gespeichertes Foto wird nicht als Avatar verwendet.
$GLOBALS['az_einstellungen']['profilfoto_uebernehmen'] = false;
$GLOBALS['az_anfragen']                                = array();
az_sync();
az_pruefen( ! array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_contains( $u, '/photo' ) ), 'Option aus: keine Foto-Abfragen' );
az_pruefen( ! str_contains( (string) get_avatar_url( $anna->ID ), 'hbaes-azuresync' ), 'Option aus: Standard-Avatar' );
$GLOBALS['az_einstellungen']['profilfoto_uebernehmen'] = true;

// Foto in Entra ID entfernt → Datei und Metas weg.
unset( $GLOBALS['az_fotos']['aztest-anna'] );
$e = az_sync();
az_pruefen( 1 === $e['aktualisiert'] && '' === $foto->datei( $anna->ID ) && ! file_exists( $foto->pfad( $neu ) ), 'Entferntes Foto gelöscht' );

// Anzeige im Profil.
$GLOBALS['az_fotos']['aztest-anna'] = array(
	'etag'  => 'W/"aztest-4"',
	'daten' => az_testbild( 120 ),
);
az_sync();
wp_set_current_user( 1 );
ob_start();
Plugin::instanz()->profilfelder->anzeigen( az_wp_benutzer( 'anna' ) );
$html = (string) ob_get_clean();
az_pruefen( str_contains( $html, 'Chefredakteurin' ) && str_contains( $html, 'Hauptstraße 1, 80331 München, Bayern, Deutschland' ), 'Profil zeigt Position und Adresse' );
az_pruefen( str_contains( $html, get_edit_user_link( $bert->ID ) ) && str_contains( $html, 'Bert Test' ), 'Manager mit Link auf sein Profil' );
ob_start();
Plugin::instanz()->profilfelder->anzeigen( get_userdata( 1 ) );
az_pruefen( '' === (string) ob_get_clean(), 'Nicht verknüpfte Benutzer ohne Abschnitt' );

// Benutzer löschen entfernt sein Foto.
$letzte = $foto->pfad( $foto->datei( $anna->ID ) );
wp_delete_user( $anna->ID );
az_pruefen( ! file_exists( $letzte ), 'Löschen des Benutzers entfernt das Foto' );
