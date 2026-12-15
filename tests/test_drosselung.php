<?php
/**
 * Wiederholung nach Drosselung (429) und vorübergehenden Ausfällen (503, 504) mit Retry-After.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\GraphClient;
use Hbaes\AzureSync\GraphFehler;
use Hbaes\AzureSync\Plugin;

require __DIR__ . '/bootstrap.php';

$graph               = Plugin::instanz()->graph;
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'anna' ) );

/**
 * Setzt die vorgeschalteten Antworten und leert die Aufzeichnungen.
 *
 * @param array $drosseln Vorgeschaltete Antworten.
 * @return void
 */
function az_drosseln( array $drosseln ): void {
	$GLOBALS['az_drosseln'] = $drosseln;
	$GLOBALS['az_warten']   = array();
	$GLOBALS['az_anfragen'] = array();
}

/**
 * Anzahl der Anfragen an Graph (ohne Token).
 *
 * @return int
 */
function az_graph_anfragen(): int {
	return count( array_filter( $GLOBALS['az_anfragen'], static fn( $a ) => str_starts_with( $a, 'https://graph.microsoft.com/' ) ) );
}

// 429 mit Retry-After in Sekunden, danach Erfolg.
az_drosseln( array( array( 429, '7' ) ) );
$benutzer = $graph->benutzer_abrufen();
az_pruefen( 1 === count( $benutzer ) && 'aztest-anna' === $benutzer[0]['objekt_id'], '429 mit Retry-After: Abfrage gelingt beim zweiten Versuch' );
az_pruefen( array( 7 ) === $GLOBALS['az_warten'] && 2 === az_graph_anfragen(), 'Wartet die von Graph verlangten 7 Sekunden, zwei Anfragen' );

// Ohne Retry-After: 2, 4, 8 Sekunden.
az_drosseln( array( array( 429, '' ), array( 429, '' ), array( 429, '' ) ) );
$benutzer = $graph->benutzer_abrufen();
az_pruefen( 1 === count( $benutzer ) && array( 2, 4, 8 ) === $GLOBALS['az_warten'], 'Ohne Retry-After: Wartezeiten 2, 4, 8 Sekunden, dann Erfolg' );

// Zu lange Wartezeit wird begrenzt.
az_drosseln( array( array( 429, '120' ) ) );
$graph->benutzer_abrufen();
az_pruefen( array( GraphClient::MAX_WARTEZEIT ) === $GLOBALS['az_warten'], 'Retry-After 120 wird auf ' . GraphClient::MAX_WARTEZEIT . ' Sekunden begrenzt' );

// Retry-After als HTTP-Datum.
az_drosseln( array( array( 503, gmdate( 'D, d M Y H:i:s', time() + 5 ) . ' GMT' ) ) );
$graph->benutzer_abrufen();
az_pruefen( 1 === count( $GLOBALS['az_warten'] ) && $GLOBALS['az_warten'][0] >= 4 && $GLOBALS['az_warten'][0] <= 6, '503 mit Retry-After als Datum: etwa 5 Sekunden' );

// Nach drei Wiederholungen ist Schluss.
az_drosseln( array( array( 429, '1' ), array( 429, '1' ), array( 429, '1' ), array( 429, '1' ) ) );
$fehler = null;
try {
	$graph->benutzer_abrufen();
} catch ( GraphFehler $e ) {
	$fehler = $e;
}
az_pruefen( $fehler && 429 === $fehler->getCode() && str_contains( $fehler->getMessage(), 'nach 3 Wiederholungen' ), 'Nach 3 Wiederholungen: GraphFehler 429 mit Hinweis' );
az_pruefen( 4 === az_graph_anfragen() && 3 === count( $GLOBALS['az_warten'] ), 'Insgesamt 4 Anfragen, 3 Wartezeiten' );

// Andere Fehler werden nicht wiederholt.
foreach ( array( 500, 404, 403 ) as $code ) {
	az_drosseln( array( array( $code, '1' ) ) );
	try {
		$graph->benutzer_abrufen();
	} catch ( GraphFehler ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		// Erwartet.
	}
	az_pruefen( 1 === az_graph_anfragen() && array() === $GLOBALS['az_warten'], "HTTP $code wird nicht wiederholt" );
}
delete_transient( $graph->token_schluessel() ); // 403 hat das Token verworfen.

// Mailversand (POST): 429 und 503 wiederholen, 504 nicht (die Mail könnte schon versendet sein).
$nachricht = array(
	'subject' => 'AZTEST',
	'body'    => array(
		'contentType' => 'Text',
		'content'     => 'Test',
	),
);
az_drosseln( array( array( 429, '2' ), array( 503, '' ) ) );
$GLOBALS['az_mails'] = array();
$graph->mail_senden( 'aztest-postfach@example.test', $nachricht, false );
az_pruefen( 1 === count( $GLOBALS['az_mails'] ) && 3 === az_graph_anfragen(), 'sendMail: 429 und 503 wiederholt, Mail genau einmal gesendet' );

az_drosseln( array( array( 504, '' ) ) );
$GLOBALS['az_mails'] = array();
$fehler              = null;
try {
	$graph->mail_senden( 'aztest-postfach@example.test', $nachricht, false );
} catch ( GraphFehler $e ) {
	$fehler = $e;
}
az_pruefen( $fehler && 504 === $fehler->getCode() && 1 === az_graph_anfragen() && array() === $GLOBALS['az_mails'], 'sendMail: 504 wird nicht wiederholt (keine doppelte Mail)' );

az_drosseln( array( array( 504, '' ) ) );
$graph->benutzer_abrufen();
az_pruefen( 2 === az_graph_anfragen(), 'GET: 504 wird wiederholt' );

// Ein ganzer Abgleich übersteht eine Drosselung.
az_drosseln( array( array( 429, '3' ) ) );
$e = az_sync();
az_pruefen( 'erfolg' === $e['status'] && 1 === $e['angelegt'], 'Abgleich mit Drosselung: Status erfolg, Anna angelegt' );
