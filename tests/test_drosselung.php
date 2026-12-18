<?php
/**
 * Wiederholung nach Drosselung (429) und vorübergehenden Ausfällen (503, 504) mit Retry-After.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\GraphClient;
use Hbaes\EntraSync\GraphFehler;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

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
	Plugin::instanz()->graph->wartezeit_zuruecksetzen();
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

// Zu lange Wartezeit: abbrechen statt warten, der Fehler nennt den Zeitpunkt für einen neuen Versuch.
az_drosseln( array( array( 429, '120' ) ) );
$fehler = null;
try {
	$graph->benutzer_abrufen();
} catch ( GraphFehler $e ) {
	$fehler = $e;
}
az_pruefen( $fehler && 429 === $fehler->getCode() && 120 === $fehler->wiederholen_nach() && str_contains( $fehler->getMessage(), 'abgebrochen statt zu warten' ), 'Retry-After 120 (> ' . GraphClient::MAX_WARTEZEIT . ' s): Abbruch mit wiederholen_nach 120' );
az_pruefen( array() === $GLOBALS['az_warten'] && 1 === az_graph_anfragen(), 'Kein Warten, keine Wiederholung' );

// Budget je Vorgang: 7 s gewartet, die nächsten 7 s würden das Budget (10 s) sprengen.
$budget = static fn(): int => 10;
add_filter( 'hbaes_entrasync_drosselung_budget', $budget );
az_drosseln( array( array( 429, '7' ), array( 429, '7' ) ) );
$fehler = null;
try {
	$graph->benutzer_abrufen();
} catch ( GraphFehler $e ) {
	$fehler = $e;
}
az_pruefen( $fehler && array( 7 ) === $GLOBALS['az_warten'] && 60 === $fehler->wiederholen_nach(), 'Budget erschöpft: einmal gewartet, dann Abbruch (neuer Versuch frühestens nach 60 s)' );
remove_filter( 'hbaes_entrasync_drosselung_budget', $budget );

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

az_drosseln( array( array( 504, '' ) ) );
$graph->benutzer_abrufen();
az_pruefen( 2 === az_graph_anfragen(), 'GET: 504 wird wiederholt' );

// Ein ganzer Abgleich übersteht eine Drosselung.
az_drosseln( array( array( 429, '3' ) ) );
$e = az_sync();
az_pruefen( 'erfolg' === $e['status'] && 1 === $e['angelegt'], 'Abgleich mit Drosselung: Status erfolg, Anna angelegt' );

// Abgleich bricht bei langer Drosselung ab. Bei Testläufen (Auslöser test) wird kein Nachlauf geplant.
$vorher = wp_next_scheduled( Plugin::NACHLAUF_HOOK );
az_drosseln( array( array( 429, '300' ) ) );
$e = az_sync();
az_pruefen( 'fehler' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'drosselt' ), 'Abgleich mit Retry-After 300: Status fehler mit Meldung' );
az_pruefen( wp_next_scheduled( Plugin::NACHLAUF_HOOK ) === $vorher && ! in_array( 'test', Synchronisierung::NACHLAUF_AUSLOESER, true ), 'Testlauf plant keinen Nachlauf' );

// Nachlauf planen (nur wenn noch keiner geplant ist, danach wieder entfernen).
if ( ! $vorher ) {
	$zeit = Synchronisierung::nachlauf_planen( 300 );
	az_pruefen( abs( $zeit - ( time() + 300 ) ) < 5 && wp_next_scheduled( Plugin::NACHLAUF_HOOK ) === $zeit, 'Nachlauf nach Retry-After geplant' );
	az_pruefen( Synchronisierung::nachlauf_planen( 30 ) === $zeit, 'Geplanter Nachlauf bleibt, kein zweiter' );
	wp_clear_scheduled_hook( Plugin::NACHLAUF_HOOK );
	$zeit = Synchronisierung::nachlauf_planen( 5 );
	az_pruefen( $zeit >= time() + MINUTE_IN_SECONDS - 5, 'Nachlauf frühestens nach einer Minute' );
	az_pruefen( Synchronisierung::nachlauf_planen( 300, true ) === $zeit && ! wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK ), 'Geplanter vollständiger Nachlauf deckt die Gruppen ab' );
	wp_clear_scheduled_hook( Plugin::NACHLAUF_HOOK );
	if ( ! wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK ) ) {
		$zeit = Synchronisierung::nachlauf_planen( 300, true );
		az_pruefen( wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK ) === $zeit && ! wp_next_scheduled( Plugin::NACHLAUF_HOOK ), 'Nachlauf nur für den Gruppenabgleich' );
		wp_clear_scheduled_hook( Plugin::NACHLAUF_GRUPPEN_HOOK );
	}
} else {
	az_pruefen( true, 'Nachlauf-Test übersprungen (echter Nachlauf geplant)' );
}

// Einzelabgleich: kurzes Budget, bei Abbruch Nachlauf je Benutzer (nur login/nachlauf, nie test).
$anna = az_wp_benutzer( 'anna' );
if ( $anna && ! wp_next_scheduled( Plugin::NACHLAUF_HOOK ) && ! wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) ) ) {
	$sync = Plugin::instanz()->synchronisierung;
	az_drosseln( array( array( 429, '120' ) ) );
	az_pruefen( '' === $sync->benutzer_aktualisieren( $anna, 'test' ) && ! wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) ), 'Einzelabgleich (test) mit Retry-After 120: kein Nachlauf' );

	az_drosseln( array( array( 429, '120' ) ) );
	$aktion = $sync->benutzer_aktualisieren( $anna, 'login' );
	$zeit   = wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) );
	az_pruefen( '' === $aktion && $zeit && abs( $zeit - ( time() + 120 ) ) < 5, 'Einzelabgleich (login) mit Retry-After 120: Nachlauf für den Benutzer in 120 s' );
	az_pruefen( isset( Synchronisierung::benutzer_nachlaeufe()[ $anna->ID ] ), 'Nachlauf erscheint in benutzer_nachlaeufe()' );
	az_pruefen( Synchronisierung::benutzer_nachlauf_planen( $anna->ID, 30 ) === $zeit, 'Geplanter Einzel-Nachlauf bleibt, kein zweiter' );

	// Anmeldung wartet nie, auch nicht bei kurzem Retry-After (Nachlauf bleibt der schon geplante).
	az_drosseln( array( array( 429, '2' ) ) );
	$aktion = $sync->benutzer_aktualisieren( $anna, 'login' );
	az_pruefen( '' === $aktion && array() === $GLOBALS['az_warten'] && 1 === az_graph_anfragen(), 'Einzelabgleich (login) mit Retry-After 2: kein Warten, Abbruch' );
	az_pruefen( wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) ) === $zeit, 'Einzelabgleich (login): bestehender Nachlauf bleibt' );

	// Im Hintergrund (hier test) gilt das volle Budget: 7 + 7 s werden abgewartet.
	az_drosseln( array( array( 429, '7' ), array( 429, '7' ) ) );
	$sync->benutzer_aktualisieren( $anna, 'test' );
	az_pruefen( array( 7, 7 ) === $GLOBALS['az_warten'], 'Einzelabgleich im Hintergrund wartet bis ' . GraphClient::MAX_WARTEZEIT_GESAMT . ' s' );

	// Nachlauf ausführen: gleicht ab, ohne neuen Nachlauf.
	wp_unschedule_event( $zeit, Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) );
	az_drosseln( array() );
	$sync->benutzer_nachlauf( $anna->ID );
	az_pruefen( ! wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $anna->ID ) ) && az_graph_anfragen() >= 1, 'Nachlauf gleicht den Benutzer ab, kein neuer Nachlauf' );
	$sync->benutzer_nachlauf( 999999999 );
	az_pruefen( true, 'Nachlauf für unbekannten Benutzer wird übersprungen' );
	// Protokolleinträge mit Auslöser nachlauf aus diesem Test entfernen.
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ausloeser = %s AND meldung LIKE %s', $wpdb->prefix . 'hbaes_entrasync_protokoll', 'nachlauf', '%' . $wpdb->esc_like( $anna->user_login ) . '%' ) );
} else {
	az_pruefen( true, 'Einzel-Nachlauf-Test übersprungen (echter Nachlauf geplant)' );
}

// Budget je Auslöser: Anmeldung und SSO warten nie, das Backend kurz, der Hintergrund lange.
az_pruefen( 0 === Synchronisierung::wartezeit( 'login' ) && 0 === Synchronisierung::wartezeit( 'sso' ), 'wartezeit(): login und sso 0 s' );
az_pruefen( Synchronisierung::ADMIN_WARTEZEIT === Synchronisierung::wartezeit( 'admin' ), 'wartezeit(): admin ' . Synchronisierung::ADMIN_WARTEZEIT . ' s' );
az_pruefen( GraphClient::MAX_WARTEZEIT_GESAMT === Synchronisierung::wartezeit( 'cron' ) && GraphClient::MAX_WARTEZEIT_GESAMT === Synchronisierung::wartezeit( 'cli' ) && GraphClient::MAX_WARTEZEIT_GESAMT === Synchronisierung::wartezeit( 'nachlauf' ), 'wartezeit(): cron, cli, nachlauf ' . GraphClient::MAX_WARTEZEIT_GESAMT . ' s' );

// SSO-Erstanmeldung wartet nicht: kurze Drosselung führt sofort zu sso_nicht_verfuegbar.
az_drosseln( array( array( 429, '2' ) ) );
$sso = Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-sso-drossel' );
az_pruefen( is_wp_error( $sso ) && 'sso_nicht_verfuegbar' === $sso->get_error_code() && array() === $GLOBALS['az_warten'], 'SSO-Erstanmeldung mit Retry-After 2: kein Warten, sso_nicht_verfuegbar' );

// Gruppenabgleich bricht bei langer Drosselung ab (Testlauf: kein Nachlauf).
$GLOBALS['az_einstellungen']['gruppen_als_rollen'] = true;
$vorher_gruppen                                    = wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK );
az_drosseln( array( array( 429, '300' ) ) );
$e = Plugin::instanz()->synchronisierung->gruppen_ausfuehren( 'test' );
az_pruefen( 'fehler' === $e['status'] && str_contains( implode( ' ', $e['fehler'] ), 'drosselt' ), 'Gruppenabgleich mit Retry-After 300: Abbruch mit Meldung' );
az_pruefen( wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK ) === $vorher_gruppen, 'Testlauf plant keinen Gruppen-Nachlauf' );
