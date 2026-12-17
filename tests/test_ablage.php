<?php
/**
 * Nicht zugestellte Mails: verschlüsselt speichern, ansehen, erneut senden, verwerfen, aufräumen.
 *
 * @package HbaesEntraSync
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB.DirectDatabaseQuery -- Testdateien, Anhänge und Rohdaten prüfen.

use Hbaes\EntraSync\Admin\NichtZugestellt;
use Hbaes\EntraSync\GraphMailer;
use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Mailversand;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Tresor;

require __DIR__ . '/bootstrap.php';

// Mails bis zum Graph-Mock durchlassen, echten Versand über mail() weiter blockieren (wie test_mail.php).
remove_filter( 'pre_wp_mail', '__return_true', 5 );
add_filter(
	'pre_wp_mail',
	static function ( $vorher ) {
		return $GLOBALS['phpmailer'] instanceof GraphMailer ? $vorher : true;
	},
	20
);

global $wpdb;
$versand   = Plugin::instanz()->mailversand;
$protokoll = Plugin::instanz()->mailprotokoll;
$an        = 'aztest_empfaenger@example.test';

$GLOBALS['az_einstellungen']['mail_aktiv']    = true;
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';

// Tresor.
az_pruefen( Tresor::verfuegbar(), 'Tresor: OpenSSL (AES-256-GCM) und zlib vorhanden' );
$geheim = Tresor::verschluesseln( 'Geheimer Text äöü' );
az_pruefen( str_starts_with( $geheim, 'v1:' ) && ! str_contains( $geheim, 'Geheimer' ), 'Tresor: verschlüsselt, Klartext nicht sichtbar' );
az_pruefen( 'Geheimer Text äöü' === Tresor::entschluesseln( $geheim ), 'Tresor: entschlüsselt' );
az_pruefen( Tresor::verschluesseln( 'x' ) !== Tresor::verschluesseln( 'x' ), 'Tresor: jedes Mal anderer IV' );
$roh                       = base64_decode( substr( $geheim, 3 ) );
$roh[ strlen( $roh ) - 1 ] = chr( ord( $roh[ strlen( $roh ) - 1 ] ) ^ 1 );
az_pruefen( null === Tresor::entschluesseln( 'v1:' . base64_encode( $roh ) ), 'Tresor: veränderte Daten werden abgelehnt' );
az_pruefen( null === Tresor::entschluesseln( 'Klartext' ) && null === Tresor::entschluesseln( 'v1:%%%' ), 'Tresor: fremdes Format wird abgelehnt' );

// Erfolgreiche Mail: kein Inhalt gespeichert.
wp_mail( $an, 'AZTEST Erfolg', 'Inhalt' );
$zeile = $protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && MailProtokoll::GESENDET === $zeile->status && empty( $zeile->gespeichert ), 'Gesendete Mail: kein Inhalt gespeichert' );

// Gescheiterte Mail mit HTML, Cc, Anhang und eingebettetem Bild.
$ablage_vorher = $protokoll->anzahl_nicht_zugestellt();
$datei         = trailingslashit( get_temp_dir() ) . 'aztest-ablage.txt';
file_put_contents( $datei, 'Inhalt des Anhangs' );
$bild      = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$bild_hook = static function ( $mailer ) use ( $bild ): void {
	$mailer->addStringEmbeddedImage( base64_decode( $bild ), 'aztestbild', 'bild.png', 'base64', 'image/png' );
};
add_action( 'phpmailer_init', $bild_hook );
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 500 );
$GLOBALS['az_mails']  = array();
$ok                   = wp_mail(
	$an,
	'AZTEST Nicht zugestellt',
	'<p>Hallo <b>Welt</b></p><img src="cid:aztestbild"><img src="https://example.test/extern.png"><script>alert(1)</script>',
	array( 'Content-Type: text/html; charset=UTF-8', 'Cc: aztest_cc@example.test' ),
	array( $datei )
);
$GLOBALS['az_fehler'] = array();
remove_action( 'phpmailer_init', $bild_hook );
$zeile = $protokoll->letzte( 1 )[0] ?? null;
az_pruefen( ! $ok && $zeile && MailProtokoll::FEHLER === $zeile->status && ! empty( $zeile->gespeichert ), 'Gescheiterte Mail: Fehler im Protokoll, Inhalt gespeichert' );
$id  = (int) $zeile->id;
$raw = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT inhalt FROM %i WHERE id = %d', MailProtokoll::tabelle(), $id ) );
az_pruefen( str_starts_with( $raw, 'v1:' ) && ! str_contains( $raw, 'Hallo' ) && ! str_contains( $raw, 'AZTEST' ), 'Gespeicherter Inhalt ist verschlüsselt' );
az_pruefen( $ablage_vorher + 1 === $protokoll->anzahl_nicht_zugestellt(), 'Anzahl nicht zugestellt' );

$daten = $versand->ablage( $id );
az_pruefen(
	is_array( $daten ) && 'AZTEST Nicht zugestellt' === $daten['nachricht']['subject'] && 'HTML' === $daten['nachricht']['body']['contentType']
		&& 'aztest_cc@example.test' === ( $daten['nachricht']['ccRecipients'][0]['emailAddress']['address'] ?? '' ),
	'Ablage: Betreff, HTML und Cc'
);
$namen = array_column( (array) ( $daten['anhaenge'] ?? array() ), 'name' );
az_pruefen( in_array( 'aztest-ablage.txt', $namen, true ) && in_array( 'bild.png', $namen, true ) && empty( $daten['anhaenge_fehlen'] ), 'Ablage: Anhang und eingebettetes Bild gespeichert' );

// Ansicht.
$html = NichtZugestellt::html( $daten, $protokoll->ablage( $id ) );
az_pruefen( str_contains( $html, 'AZTEST Nicht zugestellt' ) && str_contains( $html, 'Nicht zugestellt: ' ) && str_contains( $html, 'aztest_cc@example.test' ), 'Ansicht: Betreff, Fehlerleiste, Cc' );
az_pruefen( str_contains( $html, 'sandbox=""' ) && ! str_contains( $html, '<script>alert' ), 'Ansicht: Inhalt im abgeschotteten iframe, kein Skript im Dokument' );
az_pruefen( str_contains( $html, 'data:image/png;base64,' ) && ! str_contains( $html, 'cid:aztestbild' ), 'Ansicht: eingebettetes Bild als data-URL' );
az_pruefen( str_contains( $html, 'aztest-ablage.txt' ) && ! preg_match( '/class="anhang"[^>]*>bild\.png/', $html ), 'Ansicht: Anhang als Kachel, eingebettetes Bild nicht' );
az_pruefen( str_contains( $html, 'Externe Bilder werden nicht geladen.' ), 'Ansicht: Hinweis auf externe Bilder' );
az_pruefen( str_contains( NichtZugestellt::html( null, null ), 'kein Inhalt mehr gespeichert' ), 'Ansicht: ohne Eintrag' );
az_pruefen( str_contains( NichtZugestellt::html( null, $protokoll->ablage( $id ) ), 'nicht lesbar' ), 'Ansicht: unlesbarer Inhalt' );

// Erneut senden: Graph lehnt weiter ab.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 500 );
$ergebnis             = $versand->erneut_senden( $id );
$GLOBALS['az_fehler'] = array();
$neu                  = $protokoll->letzte( 1 )[0] ?? null;
az_pruefen( true !== $ergebnis && null !== $protokoll->ablage( $id ), 'Erneut senden gescheitert: Inhalt bleibt' );
az_pruefen( $neu && Mailversand::AUSLOESER_ERNEUT === $neu->ausloeser && MailProtokoll::FEHLER === $neu->status && empty( $neu->gespeichert ), 'Erneut senden gescheitert: eigener Eintrag ohne zweite Ablage' );

// Erneut senden: klappt.
$GLOBALS['az_mails'] = array();
$ergebnis            = $versand->erneut_senden( $id );
$mail                = $GLOBALS['az_mails'][0]['daten']['message'] ?? array();
az_pruefen( true === $ergebnis && 1 === count( $GLOBALS['az_mails'] ), 'Erneut senden: über sendMail' );
az_pruefen(
	'AZTEST Nicht zugestellt' === ( $mail['subject'] ?? '' ) && ( $mail['toRecipients'][0]['emailAddress']['address'] ?? '' ) === $an
		&& 2 === count( (array) ( $mail['attachments'] ?? array() ) ) && 'aztest-postfach@example.test' === ( $mail['from']['emailAddress']['address'] ?? '' ),
	'Erneut senden: Betreff, Empfänger, Absender, Anhänge'
);
$inline = array_values( array_filter( (array) ( $mail['attachments'] ?? array() ), static fn( $a ) => ! empty( $a['isInline'] ) ) );
az_pruefen( 'aztestbild' === ( $inline[0]['contentId'] ?? '' ) && 'Inhalt des Anhangs' === base64_decode( (string) ( array_values( array_filter( (array) $mail['attachments'], static fn( $a ) => empty( $a['isInline'] ) ) )[0]['contentBytes'] ?? '' ) ), 'Erneut senden: Anhang und eingebettetes Bild unverändert' );
$alt = $wpdb->get_row( $wpdb->prepare( 'SELECT meldung, inhalt FROM %i WHERE id = %d', MailProtokoll::tabelle(), $id ) );
az_pruefen( null === $protokoll->ablage( $id ) && null === $alt->inhalt && str_contains( (string) $alt->meldung, 'Erneut gesendet am' ), 'Erneut senden: Inhalt gelöscht, Eintrag ergänzt' );
$neu = $protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $neu && Mailversand::AUSLOESER_ERNEUT === $neu->ausloeser && MailProtokoll::GESENDET === $neu->status, 'Erneut senden: Eintrag mit Auslöser erneut' );
az_pruefen( true !== $versand->erneut_senden( $id ), 'Erneut senden: zweimal geht nicht' );

// Versand ausgeschaltet: kein erneutes Senden.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 500 );
wp_mail( $an, 'AZTEST Verwerfen', 'Text ohne HTML' );
$GLOBALS['az_fehler']                      = array();
$id2                                       = (int) ( $protokoll->letzte( 1 )[0]->id ?? 0 );
$GLOBALS['az_einstellungen']['mail_aktiv'] = false;
$GLOBALS['az_mails']                       = array();
az_pruefen( true !== $versand->erneut_senden( $id2 ) && array() === $GLOBALS['az_mails'] && null !== $protokoll->ablage( $id2 ), 'Versand aus: kein erneutes Senden' );
$GLOBALS['az_einstellungen']['mail_aktiv'] = true;
$html                                      = NichtZugestellt::html( $versand->ablage( $id2 ), $protokoll->ablage( $id2 ) );
az_pruefen( str_contains( $html, '<pre>Text ohne HTML</pre>' ), 'Ansicht: Text-Mail als pre' );

// Verwerfen.
az_pruefen( $versand->verwerfen( $id2 ) && null === $protokoll->ablage( $id2 ) && ! $versand->verwerfen( $id2 ), 'Verwerfen: Inhalt gelöscht, nur einmal' );

// Anhänge über 5 MB: ohne Anhänge gespeichert, nicht erneut sendbar.
$gross = trailingslashit( get_temp_dir() ) . 'aztest-gross.bin';
file_put_contents( $gross, random_bytes( 5 * MB_IN_BYTES + 10 ) );
$GLOBALS['az_fehler'] = array( '#/messages#' => 500 );
wp_mail( $an, 'AZTEST Groß', 'Text', array(), array( $gross ) );
$GLOBALS['az_fehler'] = array();
$id3                  = (int) ( $protokoll->letzte( 1 )[0]->id ?? 0 );
$daten3               = $versand->ablage( $id3 );
az_pruefen( is_array( $daten3 ) && ! empty( $daten3['anhaenge_fehlen'] ) && array() === $daten3['anhaenge'] && 'aztest-gross.bin' === ( $daten3['anhaenge_namen'][0]['name'] ?? '' ), 'Große Anhänge: nur Namen gespeichert' );
az_pruefen( strlen( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT inhalt FROM %i WHERE id = %d', MailProtokoll::tabelle(), $id3 ) ) ) < 10000, 'Große Anhänge: Ablage bleibt klein' );
az_pruefen( true !== $versand->erneut_senden( $id3 ), 'Große Anhänge: nicht erneut sendbar' );
az_pruefen( str_contains( NichtZugestellt::html( $daten3, $protokoll->ablage( $id3 ) ), 'anhang fehlt' ), 'Ansicht: fehlender Anhang markiert' );

// Aufräumen: Inhalte nach 30 Tagen weg, Eintrag bleibt.
$wpdb->update( MailProtokoll::tabelle(), array( 'zeitpunkt' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $id3 ) );
$protokoll->aufraeumen();
$alt = $wpdb->get_row( $wpdb->prepare( 'SELECT id, inhalt FROM %i WHERE id = %d', MailProtokoll::tabelle(), $id3 ) );
az_pruefen( $alt && null === $alt->inhalt, 'Aufräumen: Inhalt nach 30 Tagen gelöscht, Eintrag bleibt' );

// Schema.
az_pruefen( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(inhalt) FROM %i', MailProtokoll::tabelle() ) ), 'Schema: Spalte inhalt vorhanden' );

wp_delete_file( $datei );
wp_delete_file( $gross );
