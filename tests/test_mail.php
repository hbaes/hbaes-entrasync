<?php
/**
 * E-Mail-Versand über Microsoft Graph (wp_mail → sendMail).
 *
 * @package HbaesEntraSync
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Testdateien und Anhänge prüfen.

use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\GraphClient;
use Hbaes\EntraSync\GraphMailer;
use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Plugin;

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

/**
 * Letzter Eintrag im Mail-Protokoll.
 *
 * @return object|null
 */
function az_mailprotokoll(): ?object {
	return Plugin::instanz()->mailprotokoll->letzte( 1 )[0] ?? null;
}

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
$zeile = az_mailprotokoll();
az_pruefen(
	$zeile && MailProtokoll::GESENDET === $zeile->status && 'sendMail' === $zeile->verfahren && 'wp_mail' === $zeile->ausloeser && 'Betreff mit Ümlaut' === $zeile->betreff,
	'Mail-Protokoll: gesendet, sendMail, Betreff'
);
az_pruefen( $zeile && str_contains( $zeile->empfaenger, $an ) && str_contains( $zeile->empfaenger, 'Cc: aztest_cc@example.test' ) && str_contains( $zeile->empfaenger, 'Bcc: aztest_bcc@example.test' ), 'Mail-Protokoll: Empfänger mit Cc und Bcc' );
az_pruefen( $zeile && 1 === (int) $zeile->anhaenge && 18 === (int) $zeile->groesse && 'aztest-postfach@example.test' === $zeile->absender, 'Mail-Protokoll: Anhang, Größe, Absender' );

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

// Immer CC und BCC: ergänzt, ohne doppelte Empfänger.
az_pruefen(
	array( 'aztest_archiv@example.test', 'aztest_zwei@example.test' ) === Einstellungen::adressen_bereinigen( "AZTEST_Archiv@example.test; keine-adresse\naztest_zwei@example.test, aztest_archiv@example.test" ),
	'Adressliste: getrennt, klein, ungültige und doppelte verworfen'
);
az_pruefen( Einstellungen::MAX_IMMER_ADRESSEN === count( Einstellungen::adressen_bereinigen( implode( ',', array_map( static fn( $i ) => "aztest_$i@example.test", range( 1, 30 ) ) ) ) ), 'Adressliste: höchstens MAX_IMMER_ADRESSEN' );
$GLOBALS['az_einstellungen']['mail_immer_cc']  = array( 'aztest_archiv@example.test', 'aztest_cc@example.test' );
$GLOBALS['az_einstellungen']['mail_immer_bcc'] = array( 'aztest_revision@example.test', 'aztest_empfaenger@example.test' );
$GLOBALS['az_mails']                           = array();
$ok = wp_mail( $an, 'Immer Kopie', 'Text', array( 'Cc: aztest_cc@example.test' ) );
$m  = $GLOBALS['az_mails'][0]['daten']['message'] ?? array();
$cc = array_map( static fn( $e ) => $e['emailAddress']['address'], $m['ccRecipients'] ?? array() );
$bc = array_map( static fn( $e ) => $e['emailAddress']['address'], $m['bccRecipients'] ?? array() );
az_pruefen( $ok && array( 'aztest_cc@example.test', 'aztest_archiv@example.test' ) === $cc, 'Immer CC ergänzt, vorhandenes Cc nicht doppelt' );
az_pruefen( array( 'aztest_revision@example.test' ) === $bc, 'Immer BCC ergänzt, Empfänger (To) nicht zusätzlich als Bcc' );
$zeile = az_mailprotokoll();
az_pruefen( $zeile && str_contains( $zeile->empfaenger, 'Cc: aztest_archiv@example.test' ) && str_contains( $zeile->empfaenger, 'Bcc: aztest_revision@example.test' ), 'Mail-Protokoll nennt Immer CC und BCC' );
$GLOBALS['az_mails'] = array();
wp_mail( $an, 'Zweite Mail', 'Text' );
$m = $GLOBALS['az_mails'][0]['daten']['message'] ?? array();
az_pruefen( 2 === count( $m['ccRecipients'] ?? array() ) && 1 === count( $m['bccRecipients'] ?? array() ), 'Nächste Mail: Kopien wieder genau einmal' );
$GLOBALS['az_einstellungen']['mail_immer_cc']  = array();
$GLOBALS['az_einstellungen']['mail_immer_bcc'] = array();

// Große Anhänge (über 3 MB): Entwurf, kleiner Anhang direkt, großer per Upload-Session in Teilen, dann senden.
$gross = trailingslashit( get_temp_dir() ) . 'aztest-gross.bin';
file_put_contents( $gross, str_repeat( 'x', 7 * MB_IN_BYTES ) );
$GLOBALS['az_mails'] = array();
$ok                  = wp_mail( $an, 'Groß', 'Text', '', array( $datei, $gross ) );
$mail                = $GLOBALS['az_mails'][0] ?? array();
$entwurf             = reset( $GLOBALS['az_entwuerfe'] );
$upload              = reset( $GLOBALS['az_uploads'] );
az_pruefen( $ok && 1 === count( $GLOBALS['az_mails'] ) && 'entwurf' === ( $mail['methode'] ?? '' ) && $entwurf && $entwurf['gesendet'] && ! $entwurf['geloescht'], 'Über 3 MB: Entwurf angelegt und gesendet' );
az_pruefen( $entwurf && 'aztest-postfach@example.test' === $entwurf['postfach'] && ! isset( $entwurf['nachricht']['attachments'] ) && 'Groß' === ( $entwurf['nachricht']['subject'] ?? '' ), 'Entwurf im Postfach, ohne eingebettete Anhänge' );
az_pruefen(
	$entwurf && array(
		array(
			'name'      => 'aztest-anhang.txt',
			'groesse'   => 18,
			'verfahren' => 'direkt',
		),
		array(
			'name'      => 'aztest-gross.bin',
			'groesse'   => 7 * MB_IN_BYTES,
			'verfahren' => 'upload',
		),
	) === $entwurf['anhaenge'],
	'Kleiner Anhang direkt, großer per Upload-Session'
);
az_pruefen( $upload && (int) ceil( 7 * MB_IN_BYTES / GraphClient::UPLOAD_TEIL ) === $upload['teile'] && ! $upload['token'], 'Upload in ' . ( $upload['teile'] ?? 0 ) . ' Teilen mit Content-Range, ohne Token' );
$zeile = az_mailprotokoll();
az_pruefen( $zeile && MailProtokoll::GESENDET === $zeile->status && 'upload' === $zeile->verfahren && 2 === (int) $zeile->anhaenge && 7 * MB_IN_BYTES + 18 === (int) $zeile->groesse, 'Mail-Protokoll: Verfahren upload, 2 Anhänge, Größe' );

// Upload scheitert (z. B. ohne Mail.ReadWrite): Entwurf wird gelöscht, wp_mail() liefert false.
$GLOBALS['az_entwuerfe']   = array();
$GLOBALS['az_mails']       = array();
$GLOBALS['az_fehler_mail'] = array();
$GLOBALS['az_fehler']      = array( '#/createUploadSession$#' => 403 );
$ok                        = wp_mail( $an, 'Groß Fehler', 'Text', '', array( $gross ) );
$GLOBALS['az_fehler']      = array();
$entwurf                   = reset( $GLOBALS['az_entwuerfe'] );
az_pruefen( ! $ok && array() === $GLOBALS['az_mails'] && $entwurf && $entwurf['geloescht'] && ! $entwurf['gesendet'], 'Upload-Fehler: nicht gesendet, Entwurf gelöscht' );
az_pruefen( str_contains( implode( ' ', $GLOBALS['az_fehler_mail'] ), 'Mail.ReadWrite' ), 'Upload-Fehler nennt Mail.ReadWrite' );
$zeile = az_mailprotokoll();
az_pruefen( $zeile && MailProtokoll::FEHLER === $zeile->status && 'upload' === $zeile->verfahren && 'Groß Fehler' === $zeile->betreff, 'Mail-Protokoll: Upload-Fehler' );
delete_transient( Plugin::instanz()->graph->token_schluessel() ); // 403 hat das Token verworfen.

// Graph-Fehler: wp_mail() liefert false, wp_mail_failed, Eintrag im Mail-Protokoll ohne Inhalt.
$sync_vorher               = Plugin::instanz()->protokoll->letzte( 1 )[0]->id ?? 0;
$GLOBALS['az_http_code']   = 403;
$GLOBALS['az_fehler_mail'] = array();
$ok                        = wp_mail( $an, 'Fehler', 'Geheimer Inhalt' );
$GLOBALS['az_http_code']   = 200;
$zeile                     = az_mailprotokoll();
az_pruefen( ! $ok && str_contains( implode( ' ', $GLOBALS['az_fehler_mail'] ), 'Mail.Send' ), 'Graph-Fehler: wp_mail() false, wp_mail_failed nennt Mail.Send' );
az_pruefen( $zeile && MailProtokoll::FEHLER === $zeile->status && str_contains( (string) $zeile->empfaenger, $an ) && 'Fehler' === $zeile->betreff && str_contains( (string) $zeile->meldung, 'Mail.Send' ), 'Mail-Protokoll mit Empfänger, Betreff und Fehler' );
az_pruefen( $zeile && ! str_contains( wp_json_encode( $zeile ), 'Geheimer Inhalt' ), 'Mail-Protokoll enthält keinen Inhalt' );
az_pruefen( ( Plugin::instanz()->protokoll->letzte( 1 )[0]->id ?? 0 ) === $sync_vorher, 'Sync-Protokoll bekommt keine Mail-Einträge mehr' );
delete_transient( Plugin::instanz()->graph->token_schluessel() );

// Fehler vor dem Versand (keine gültige Adresse): steht ebenfalls im Mail-Protokoll.
$ok    = wp_mail( 'aztest_ungueltig', 'Ungültig', 'Text' );
$zeile = az_mailprotokoll();
az_pruefen( ! $ok && $zeile && MailProtokoll::FEHLER === $zeile->status && 'Ungültig' === $zeile->betreff && str_starts_with( (string) $zeile->meldung, 'Vor dem Versand:' ), 'Fehler vor dem Versand im Mail-Protokoll' );

// Testmail.
$GLOBALS['az_mails'] = array();
$ergebnis            = $versand->testmail( $an );
az_pruefen( true === $ergebnis && 'Sync for Microsoft Entra ID: Testmail' === ( $GLOBALS['az_mails'][0]['daten']['message']['subject'] ?? '' ), 'Testmail über Graph' );
az_pruefen( 'test' === ( az_mailprotokoll()->ausloeser ?? '' ), 'Mail-Protokoll: Testmail mit Auslöser test' );
az_pruefen( true !== $versand->testmail( 'keine-adresse' ), 'Testmail an ungültige Adresse abgelehnt' );

// Wieder ausschalten: normaler PHPMailer.
$GLOBALS['az_einstellungen']['mail_aktiv'] = false;
$GLOBALS['az_mails']                       = array();
wp_mail( $an, 'Wieder aus', 'Text' );
az_pruefen( ! ( $GLOBALS['phpmailer'] instanceof GraphMailer ) && array() === $GLOBALS['az_mails'], 'Ausschalten stellt den normalen PHPMailer wieder her' );

wp_delete_file( $datei );
wp_delete_file( $gross );
