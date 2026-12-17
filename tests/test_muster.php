<?php
/**
 * Mustervergleich für White-/Blacklists und das Aufräumen des Protokolls.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Muster;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Protokoll;

require __DIR__ . '/bootstrap.php';

az_pruefen( Muster::passt( 'Anna@Firma.de', 'anna@firma.de' ), 'Exakter Wert, Groß-/Kleinschreibung egal' );
az_pruefen( ! Muster::passt( 'anna@firma.de.evil', 'anna@firma.de' ), 'Ohne Platzhalter zählt der ganze Wert' );
az_pruefen( Muster::passt( 'anna@firma.de', '*@firma.de' ) && Muster::passt( 'anna@firma.de', '%@firma.de' ), '* und % als Platzhalter' );
az_pruefen( Muster::passt( 'gast_x.com#EXT#@t.onmicrosoft.com', '*#EXT#*' ), 'Platzhalter in der Mitte' );
az_pruefen( Muster::passt( 'a.b', 'a.b' ) && ! Muster::passt( 'axb', 'a.b' ), 'Punkt ist kein Regex-Zeichen' );
az_pruefen( Muster::passt( 'Müller', 'MÜLL*' ), 'Umlaute ohne Groß-/Kleinschreibung' );
az_pruefen( Muster::passt( '', '*' ) && ! Muster::trifft( array( '' ), array( '*' ) ), 'Leere Werte zählen bei trifft() nicht' );

az_pruefen( Muster::zugelassen( array( 'x' ), array(), array() ), 'Leere Listen lassen alles zu' );
az_pruefen( ! Muster::zugelassen( array( 'x' ), array( 'y*' ), array() ), 'Whitelist ohne Treffer schließt aus' );
az_pruefen( ! Muster::zugelassen( array( 'yz' ), array( 'y*' ), array( '*z' ) ), 'Blacklist hat Vorrang vor der Whitelist' );
az_pruefen( Muster::zugelassen( array( 'nein', 'yz' ), array( 'y*' ), array() ), 'Ein passender Wert reicht' );

// Aufräumen: Einträge älter als 3 Monate werden gelöscht, jüngere bleiben.
global $wpdb;
$protokoll = Plugin::instanz()->protokoll;
$alt       = gmdate( 'Y-m-d H:i:s', strtotime( '-3 months -1 day' ) );
$jung      = gmdate( 'Y-m-d H:i:s', strtotime( '-3 months +1 day' ) );
$ids       = array();
foreach ( array( $alt, $jung ) as $zeitpunkt ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->insert(
		$protokoll->tabelle(),
		array(
			'zeitpunkt' => $zeitpunkt,
			'ausloeser' => 'test',
			'status'    => 'erfolg',
		)
	);
	$ids[] = (int) $wpdb->insert_id;
}
$protokoll->aufraeumen();
$uebrig = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id IN (%d, %d)', $protokoll->tabelle(), $ids[0], $ids[1] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
az_pruefen( array( $ids[1] ) === $uebrig, 'Aufräumen löscht nur Einträge älter als 3 Monate' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->delete( $protokoll->tabelle(), array( 'id' => $ids[1] ) );

az_pruefen( false !== wp_next_scheduled( Plugin::AUFRAEUMEN_HOOK ), 'Tägliches Aufräumen ist geplant' );
az_pruefen( 3 === Protokoll::AUFBEWAHRUNG_MONATE, 'Aufbewahrung 3 Monate' );
