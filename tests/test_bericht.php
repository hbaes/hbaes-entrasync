<?php
/**
 * Zusammenfassung per E-Mail: Termine, Daten aus dem Protokoll und (per Filter) Mails, Text, Versand nur bei Ereignissen.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Bericht;
use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\Plugin;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$bericht = Plugin::instanz()->bericht;

// Einträge in einem Zeitraum weit in der Vergangenheit, damit echte Einträge nicht stören. Am Ende wieder löschen.
$GLOBALS['az_bericht_ids'] = array( 'protokoll' => array() );
register_shutdown_function(
	static function (): void {
		global $wpdb;
		foreach ( $GLOBALS['az_bericht_ids']['protokoll'] as $id ) {
			$wpdb->delete( Plugin::instanz()->protokoll->tabelle(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
);

/**
 * Abgleich ins Protokoll schreiben (Zeitpunkt UTC).
 *
 * @param string               $zeitpunkt Zeitpunkt.
 * @param array<string, mixed> $werte     Spalten.
 * @return void
 */
function az_lauf( string $zeitpunkt, array $werte ): void {
	global $wpdb;
	$wpdb->insert(
		Plugin::instanz()->protokoll->tabelle(),
		array_merge(
			array(
				'zeitpunkt' => $zeitpunkt,
				'ausloeser' => 'cron',
				'status'    => 'erfolg',
				'meldung'   => '',
			),
			$werte
		)
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$GLOBALS['az_bericht_ids']['protokoll'][] = (int) $wpdb->insert_id;
}

// Mails kommen per Filter (Graph Mail for Microsoft Entra ID), hier nur aus den Testdaten. null = kein Mail-Protokoll.
$GLOBALS['az_bericht_mails_daten'] = null;
add_filter(
	'hbaes_entrasync_bericht_mails',
	static fn( $vorher, int $von ) => gmdate( 'Y-m-d H:i', $von ) === '2001-03-05 00:00' ? $GLOBALS['az_bericht_mails_daten'] : null,
	PHP_INT_MAX,
	2
);

$von = strtotime( '2001-03-05 00:00:00 UTC' );
$bis = $von + DAY_IN_SECONDS;

// Leerer Zeitraum.
$leer           = $bericht->daten( $von, $bis );
$leer['secret'] = null;
az_pruefen( 0 === $leer['laeufe'] && null === $leer['gesendet'] && ! Bericht::hat_ereignisse( $leer ), 'Leerer Zeitraum: keine Ereignisse' );

az_pruefen( ! str_contains( Bericht::mail( $leer )['text'], 'E-MAILS' ), 'Ohne Mail-Protokoll: kein Abschnitt E-Mails' );

az_lauf( '2001-03-05 06:00:00', array( 'unveraendert' => 12 ) );
$ruhig           = $bericht->daten( $von, $bis );
$ruhig['secret'] = null;
az_pruefen( 1 === $ruhig['laeufe'] && ! Bericht::hat_ereignisse( $ruhig ), 'Lauf ohne Änderungen: keine Ereignisse' );

az_lauf(
	'2001-03-05 07:00:00',
	array(
		'angelegt'    => 2,
		'deaktiviert' => 1,
		'meldung'     => "Benutzer: 1 ohne Rolle bekamen die Standardrolle „subscriber“.\nAngelegt (2): anna; bert\nDeaktiviert (1): carl (fehlt in Entra ID)\nAktualisiert (1): dora (Foto)",
	)
);
az_lauf(
	'2001-03-05 08:00:00',
	array(
		'status'  => 'fehler',
		'meldung' => "Graph-Fehler 403: Zugriff verweigert\nzweite Zeile",
	)
);
az_lauf(
	'2001-03-05 09:00:00',
	array(
		'geloescht' => 1,
		'meldung'   => 'Gelöscht (seit mindestens 30 Tagen deaktiviert, ohne Inhalte): emil, fritz',
	)
);
az_lauf(
	'2001-03-05 10:00:00',
	array(
		'ausloeser' => 'test',
		'angelegt'  => 5,
	)
);
az_lauf(
	'2001-03-05 10:30:00',
	array(
		'probelauf' => 1,
		'angelegt'  => 7,
	)
);
az_lauf(
	'2001-03-05 10:40:00',
	array(
		'ausloeser' => 'mail',
		'status'    => 'fehler',
		'meldung'   => 'E-Mail an x: alt',
	)
);
az_lauf( '2001-03-06 01:00:00', array( 'angelegt' => 9 ) );
$GLOBALS['az_bericht_mails_daten'] = array(
	'gesendet'    => 1,
	'gescheitert' => array(
		array(
			'zeitpunkt'  => strtotime( '2001-03-05 12:00:00 UTC' ),
			'empfaenger' => "b@example.test\nCc: c@example.test",
			'betreff'    => 'Bestellung',
			'meldung'    => 'Graph-Fehler 404',
		),
	),
);

$daten           = $bericht->daten( $von, $bis );
$daten['secret'] = null;
az_pruefen( 4 === $daten['laeufe'], 'Läufe ohne Tests, Probeläufe, alte Mailfehler und außerhalb des Zeitraums (' . $daten['laeufe'] . ')' );
az_pruefen( 2 === $daten['summen']['angelegt'] && 1 === $daten['summen']['deaktiviert'] && 1 === $daten['summen']['geloescht'], 'Summen der Zähler' );
az_pruefen( 3 === $daten['status']['erfolg'] && 1 === $daten['status']['fehler'], 'Läufe je Status' );
az_pruefen( 1 === count( $daten['fehler'] ) && 'Graph-Fehler 403: Zugriff verweigert' === $daten['fehler'][0]['text'], 'Fehler mit erster Zeile der Meldung' );
az_pruefen( array( 'anna', 'bert' ) === $daten['benutzer']['Angelegt'] && array( 'carl (fehlt in Entra ID)' ) === $daten['benutzer']['Deaktiviert'] && array( 'emil', 'fritz' ) === $daten['benutzer']['Gelöscht'], 'Benutzer aus den Einzelheiten' );
az_pruefen( ! in_array( 'dora (Foto)', array_merge( ...array_values( $daten['benutzer'] ) ), true ), 'Aktualisierte Benutzer werden nicht einzeln aufgeführt' );
az_pruefen( 1 === $daten['gesendet'] && 1 === count( $daten['gescheitert'] ), 'Mails aus dem Filter' );
az_pruefen( 'b@example.test' === $daten['gescheitert'][0]['empfaenger'] && 'Bestellung' === $daten['gescheitert'][0]['betreff'], 'Gescheiterte Mail mit Empfänger und Betreff' );
az_pruefen( Bericht::hat_ereignisse( $daten ), 'Änderungen sind Ereignisse' );

$mail = Bericht::mail( $daten );
az_pruefen( str_contains( $mail['betreff'], 'Zusammenfassung' ) && str_contains( $mail['betreff'], '2' ), 'Betreff nennt die Zahl der Probleme' );
foreach ( array( 'E-MAILS', 'anna, bert', 'carl (fehlt in Entra ID)', 'emil, fritz', 'Graph-Fehler 403', 'Bestellung', 'Graph-Fehler 404', 'tab=protokoll' ) as $teil ) {
	az_pruefen( str_contains( $mail['text'], $teil ), 'Text enthält „' . $teil . '“' );
}

// Änderungen ohne Einzelheiten (Einträge vor 1.5.0): Hinweis statt „keine Benutzer“.
$alt                       = $daten;
$alt['benutzer']           = array_fill_keys( array_keys( $daten['benutzer'] ), array() );
$alt['summen']['angelegt'] = 3;
$text                      = Bericht::mail( $alt )['text'];
az_pruefen( str_contains( $text, '5 Änderungen ohne Namen' ) && ! str_contains( $text, 'Keine Benutzer angelegt' ), 'Änderungen ohne Namen: Hinweis' );
az_pruefen( ! str_contains( Bericht::mail( $daten )['text'], 'ohne Namen' ), 'Alle Änderungen mit Namen: kein Hinweis' );

// Secret läuft bald ab: auch ohne andere Ereignisse senden.
$ruhig['secret'] = array(
	'ende'   => time() + 10 * DAY_IN_SECONDS,
	'tage'   => 10,
	'quelle' => 'graph',
	'name'   => 'x',
);
az_pruefen( Bericht::hat_ereignisse( $ruhig ), 'Secret läuft bald ab: Ereignis' );
$ruhig['secret']['tage'] = 200;
az_pruefen( ! Bericht::hat_ereignisse( $ruhig ), 'Secret mit viel Zeit: kein Ereignis' );

// Nur bei Problemen.
$ruhig['secret']['tage'] = 10;
az_pruefen( Bericht::hat_ereignisse( $ruhig, true ) && Bericht::hat_probleme( $ruhig ), 'Nur Probleme: Secret läuft bald ab zählt' );
$ruhig['secret']['tage']        = 200;
$nur_aenderungen                = $daten;
$nur_aenderungen['secret']      = null;
$nur_aenderungen['gescheitert'] = array();
$nur_aenderungen['fehler']      = array();
$nur_aenderungen['status']      = array( 'erfolg' => 1 );
az_pruefen( Bericht::hat_ereignisse( $nur_aenderungen ) && ! Bericht::hat_ereignisse( $nur_aenderungen, true ), 'Nur Probleme: Änderungen und gesendete Mails allein reichen nicht' );
az_pruefen( Bericht::hat_ereignisse( $daten, true ), 'Nur Probleme: Fehler und gescheiterte Mails zählen' );

// Termine (Zeitzone der Site).
$jetzt  = ( new DateTimeImmutable( '2026-03-04 10:30', wp_timezone() ) )->getTimestamp(); // Mittwoch.
$termin = Bericht::naechster_termin( 'taeglich', 7, $jetzt );
az_pruefen( '2026-03-05 07:00' === wp_date( 'Y-m-d H:i', $termin ), 'Täglich: morgen 07:00 (' . wp_date( 'Y-m-d H:i', $termin ) . ')' );
$termin = Bericht::naechster_termin( 'taeglich', 18, $jetzt );
az_pruefen( '2026-03-04 18:00' === wp_date( 'Y-m-d H:i', $termin ), 'Täglich: heute 18:00' );
$termin = Bericht::naechster_termin( 'woechentlich', 7, $jetzt );
az_pruefen( '2026-03-09 07:00' === wp_date( 'Y-m-d H:i', $termin ), 'Wöchentlich: nächster Montag 07:00 (' . wp_date( 'Y-m-d H:i', $termin ) . ')' );
$montag = ( new DateTimeImmutable( '2026-03-09 06:00', wp_timezone() ) )->getTimestamp();
az_pruefen( '2026-03-09 07:00' === wp_date( 'Y-m-d H:i', Bericht::naechster_termin( 'woechentlich', 7, $montag ) ), 'Wöchentlich am Montag vor der Uhrzeit: heute' );

// Einstellungen bereinigen (ohne zu speichern).
$GLOBALS['az_einstellungen']['bericht_an'] = array();
az_pruefen( array( (string) get_option( 'admin_email' ) ) === $bericht->empfaenger(), 'Ohne Empfänger: Administrator-Adresse' );
$bereinigt = Plugin::instanz()->einstellungen->bereinigen(
	array(
		'_tab'               => 'bericht',
		'bericht_intervall'  => 'stuendlich',
		'bericht_stunde'     => '99',
		'bericht_an'         => 'x@example.test, kaputt',
		'bericht_nur_fehler' => '1',
	)
);
az_pruefen( true === $bereinigt['bericht_nur_fehler'], 'Bereinigung: nur bei Problemen' );
az_pruefen( 'aus' === $bereinigt['bericht_intervall'] && 23 === $bereinigt['bericht_stunde'] && array( 'x@example.test' ) === $bereinigt['bericht_an'], 'Bereinigung: Intervall, Stunde, Adressen' );
az_pruefen( in_array( 'bericht_intervall', Einstellungen::TABS['bericht'], true ), 'Felder auf dem Tab Zusammenfassung' );

// Versand: nur bei Ereignissen, mit Auslöser „bericht“ (Action für das Mail-Protokoll von Graph Mail).
$GLOBALS['az_bericht_ausloeser'] = array();
add_action(
	'hbaes_entra_graphmail_ausloeser',
	static function ( $ausloeser ): void {
		$GLOBALS['az_bericht_ausloeser'][] = $ausloeser;
	}
);
$GLOBALS['az_einstellungen']['bericht_an'] = array( 'bericht@example.test' );
$GLOBALS['az_bericht_mails']               = array();
$abfangen                                  = static function ( $rueckgabe, array $mail ) {
	$GLOBALS['az_bericht_mails'][] = $mail;
	return $rueckgabe;
};
add_filter( 'pre_wp_mail', $abfangen, 4, 2 );
az_pruefen( array() === $bericht->senden( $von + 12 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS, $von + 12 * HOUR_IN_SECONDS + 45 * MINUTE_IN_SECONDS ) && ! $GLOBALS['az_bericht_mails'], 'Ohne Ereignisse: keine Mail' );
$GLOBALS['az_bericht_ausloeser'] = array();
az_pruefen( array( 'bericht@example.test' ) === $bericht->senden( $von, $bis ) && 1 === count( $GLOBALS['az_bericht_mails'] ), 'Mit Ereignissen: Mail an die Empfänger' );
az_pruefen( array( 'bericht', '' ) === $GLOBALS['az_bericht_ausloeser'], 'Auslöser „bericht“ nur für diese Mail gesetzt' );
az_pruefen( array( 'bericht@example.test' ) === (array) $GLOBALS['az_bericht_mails'][0]['to'] && str_contains( $GLOBALS['az_bericht_mails'][0]['message'], 'anna, bert' ), 'Mail mit Text der Zusammenfassung' );
az_pruefen( 1 === count( $bericht->senden( $von + 12 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS, $von + 12 * HOUR_IN_SECONDS + 45 * MINUTE_IN_SECONDS, true ) ), 'Mit „immer“: auch ohne Ereignisse' );
$GLOBALS['az_einstellungen']['bericht_nur_fehler'] = true;
$GLOBALS['az_bericht_mails']                       = array();
add_filter( 'hbaes_entrasync_secret_warntage', '__return_zero' );
$probleme_vorher = $bericht->senden( $von, $bis );
remove_filter( 'hbaes_entrasync_secret_warntage', '__return_zero' );
az_pruefen( array( 'bericht@example.test' ) === $probleme_vorher, 'Nur Probleme: Zeitraum mit Fehlern wird gesendet' );
$GLOBALS['az_einstellungen']['bericht_nur_fehler'] = false;
remove_filter( 'pre_wp_mail', $abfangen, 4 );
