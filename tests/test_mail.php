<?php
/**
 * E-Mail-Versand über Microsoft Graph (wp_mail → sendMail).
 *
 * @package HbaesAzureSync
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Testdateien und Anhänge prüfen.

use Hbaes\AzureSync\GraphMailer;
use Hbaes\AzureSync\Plugin;

require __DIR__ . '/bootstrap.php';

// Der Bootstrap unterdrückt alle Mails (pre_wp_mail, Priorität 5). Hier sollen sie bis zum Graph-Mock kommen. Ein
// Schutz mit Priorität 20 verhindert weiterhin jeden echten Versand über mail(), wenn GraphMailer nicht aktiv ist.
remove_filter( 'pre_wp_mail', '__return_true', 5 );
$GLOBALS['az_blockiert'] = 0;
add_filter(
	'pre_wp_mail',
	static function ( $vorher ) {
		if ( $GLOBALS['phpmailer'] instanceof GraphMailer ) {
			return $vorher;
		}
		++$GLOBALS['az_blockiert'];
		return true;
	},
	20
);

$GLOBALS['az_fehler_mail'] = array();
add_action(
	'wp_mail_failed',
	static function ( WP_Error $fehler ): void {
		$GLOBALS['az_fehler_mail'][] = $fehler->get_error_message();
	}
);

$versand = Plugin::instanz()->mailversand;
$an      = 'aztest_empfaenger@example.test';

// Ausgeschaltet: kein Graph.
$GLOBALS['az_einstellungen']['mail_aktiv']    = false;
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';
wp_mail( $an, 'Aus', 'Text' );
az_pruefen( ! $versand->aktiv() && array() === $GLOBALS['az_mails'] && 1 === $GLOBALS['az_blockiert'], 'Ausgeschaltet: kein Versand über Graph' );
az_pruefen( true !== $versand->testmail( $an ), 'Ausgeschaltet: Testmail wird abgelehnt' );

// Eingeschaltet, aber ohne gültiges Postfach: nicht aktiv.
$GLOBALS['az_einstellungen']['mail_aktiv']    = true;
$GLOBALS['az_einstellungen']['mail_absender'] = 'kein-postfach';
az_pruefen( ! $versand->aktiv(), 'Ohne gültiges Absenderpostfach nicht aktiv' );
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';
az_pruefen( $versand->aktiv(), 'Mit Postfach und Zugangsdaten aktiv' );

// Vollständige Mail: HTML, Cc, Bcc, abweichender Absender, X-Header, Anhang.
$datei = trailingslashit( get_temp_dir() ) . 'aztest-anhang.txt';
file_put_contents( $datei, 'Inhalt des Anhangs' );
$ok   = wp_mail(
	$an,
	'Betreff mit Ümlaut',
	'<p>Hallo</p>',
	array(
		'Content-Type: text/html; charset=UTF-8',
		'From: Besucher <aztest_besucher@example.test>',
		'Cc: aztest_cc@example.test',
		'Bcc: aztest_bcc@example.test',
		'X-Aztest: 1',
	),
	array( $datei )
);
$mail = $GLOBALS['az_mails'][0] ?? array();
$m    = $mail['daten']['message'] ?? array();
az_pruefen( $ok && 1 === count( $GLOBALS['az_mails'] ), 'wp_mail() sendet über Graph' );
az_pruefen( 'aztest-postfach@example.test' === ( $mail['postfach'] ?? '' ) && 'POST' === ( $mail['methode'] ?? '' ), 'POST an /users/{postfach}/sendMail' );
az_pruefen( 'Betreff mit Ümlaut' === ( $m['subject'] ?? '' ), 'Betreff mit Umlaut' );
az_pruefen( 'HTML' === ( $m['body']['contentType'] ?? '' ) && '<p>Hallo</p>' === ( $m['body']['content'] ?? '' ), 'HTML-Inhalt' );
az_pruefen( 'aztest_empfaenger@example.test' === ( $m['toRecipients'][0]['emailAddress']['address'] ?? '' ), 'Empfänger' );
az_pruefen( 'aztest_cc@example.test' === ( $m['ccRecipients'][0]['emailAddress']['address'] ?? '' ), 'Cc' );
az_pruefen( 'aztest_bcc@example.test' === ( $m['bccRecipients'][0]['emailAddress']['address'] ?? '' ), 'Bcc' );
az_pruefen( 'aztest-postfach@example.test' === ( $m['from']['emailAddress']['address'] ?? '' ) && 'Besucher' === ( $m['from']['emailAddress']['name'] ?? '' ), 'Absender ist das Postfach, Name bleibt' );
az_pruefen( 'aztest_besucher@example.test' === ( $m['replyTo'][0]['emailAddress']['address'] ?? '' ), 'Abweichender Absender wird Reply-To' );
az_pruefen( 'X-Aztest' === ( $m['internetMessageHeaders'][0]['name'] ?? '' ), 'X-Header übernommen' );
az_pruefen(
	'aztest-anhang.txt' === ( $m['attachments'][0]['name'] ?? '' ) && 'Inhalt des Anhangs' === base64_decode( (string) ( $m['attachments'][0]['contentBytes'] ?? '' ) ),
	'Anhang mit Inhalt'
);
az_pruefen( true === ( $mail['daten']['saveToSentItems'] ?? null ), 'In Gesendete Elemente (Standard)' );

// Standardabsender von WordPress: kein Reply-To, Name = Seitentitel. Gesendete Elemente aus.
$GLOBALS['az_einstellungen']['mail_gesendete_speichern'] = false;
$GLOBALS['az_mails']                                     = array();
wp_mail( $an, 'Standard', 'Text' );
$mail = $GLOBALS['az_mails'][0] ?? array();
$m    = $mail['daten']['message'] ?? array();
az_pruefen( 'Text' === ( $m['body']['contentType'] ?? '' ) && ! isset( $m['replyTo'] ), 'Text-Mail ohne Reply-To beim Standardabsender' );
az_pruefen( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) === ( $m['from']['emailAddress']['name'] ?? '' ), 'Name „WordPress“ wird zum Seitentitel' );
az_pruefen( false === ( $mail['daten']['saveToSentItems'] ?? null ), 'Gesendete Elemente abgeschaltet' );

// Gesetztes Reply-To bleibt, der abweichende Absender ersetzt es nicht.
$GLOBALS['az_mails'] = array();
wp_mail( $an, 'Reply', 'Text', array( 'From: aztest_besucher@example.test', 'Reply-To: aztest_antwort@example.test' ) );
$m = $GLOBALS['az_mails'][0]['daten']['message'] ?? array();
az_pruefen( 1 === count( $m['replyTo'] ?? array() ) && 'aztest_antwort@example.test' === $m['replyTo'][0]['emailAddress']['address'], 'Vorhandenes Reply-To bleibt' );

// Zu große Anhänge.
$gross = trailingslashit( get_temp_dir() ) . 'aztest-gross.bin';
file_put_contents( $gross, str_repeat( 'x', 3 * MB_IN_BYTES + 1 ) );
$GLOBALS['az_mails'] = array();
$ok                  = wp_mail( $an, 'Groß', 'Text', '', array( $gross ) );
az_pruefen( ! $ok && array() === $GLOBALS['az_mails'] && str_contains( implode( ' ', $GLOBALS['az_fehler_mail'] ), '3 MB' ), 'Anhänge über 3 MB werden abgelehnt' );

// Graph-Fehler: wp_mail() liefert false, wp_mail_failed, Protokolleintrag ohne Inhalt.
$GLOBALS['az_http_code']   = 403;
$GLOBALS['az_fehler_mail'] = array();
$ok                        = wp_mail( $an, 'Fehler', 'Geheimer Inhalt' );
$GLOBALS['az_http_code']   = 200;
$zeile                     = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( ! $ok && str_contains( implode( ' ', $GLOBALS['az_fehler_mail'] ), 'Mail.Send' ), 'Graph-Fehler: wp_mail() false, wp_mail_failed nennt Mail.Send' );
az_pruefen( $zeile && 'mail' === $zeile->ausloeser && 'fehler' === $zeile->status && str_contains( (string) $zeile->meldung, $an ) && str_contains( (string) $zeile->meldung, '„Fehler“' ), 'Protokoll mit Empfänger und Betreff' );
az_pruefen( $zeile && ! str_contains( (string) $zeile->meldung, 'Geheimer Inhalt' ), 'Protokoll enthält keinen Inhalt' );

// Testmail.
$GLOBALS['az_mails'] = array();
$ergebnis            = $versand->testmail( $an );
az_pruefen( true === $ergebnis && 'Azure-Sync: Testmail' === ( $GLOBALS['az_mails'][0]['daten']['message']['subject'] ?? '' ), 'Testmail über Graph' );
az_pruefen( true !== $versand->testmail( 'keine-adresse' ), 'Testmail an ungültige Adresse abgelehnt' );

// Wieder ausschalten: normaler PHPMailer.
$GLOBALS['az_einstellungen']['mail_aktiv'] = false;
$GLOBALS['az_mails']                       = array();
wp_mail( $an, 'Wieder aus', 'Text' );
az_pruefen( ! ( $GLOBALS['phpmailer'] instanceof GraphMailer ) && array() === $GLOBALS['az_mails'], 'Ausschalten stellt den normalen PHPMailer wieder her' );

wp_delete_file( $datei );
wp_delete_file( $gross );
