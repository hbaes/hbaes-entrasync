<?php
/**
 * Automatische Wiederholung nicht zugestellter Mails und SMTP als Ausweichweg.
 *
 * @package HbaesEntraSync
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Rohdaten prüfen.

use Hbaes\EntraSync\GraphFehler;
use Hbaes\EntraSync\GraphMailer;
use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Mailversand;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\SmtpVersand;
use Hbaes\EntraSync\Tresor;

require __DIR__ . '/bootstrap.php';

// Mails bis zum Graph-Mock durchlassen, echten Versand über mail() weiter blockieren.
remove_filter( 'pre_wp_mail', '__return_true', 5 );
add_filter(
	'pre_wp_mail',
	static function ( $vorher ) {
		return $GLOBALS['phpmailer'] instanceof GraphMailer ? $vorher : true;
	},
	20
);

// SMTP nie wirklich verbinden: Filter fängt jede Instanz ab.
$GLOBALS['az_smtp']          = array();
$GLOBALS['az_smtp_ergebnis'] = true;
add_filter(
	'hbaes_entrasync_smtp_versand',
	static function ( $vorher, $mailer ) {
		$GLOBALS['az_smtp'][] = $mailer;
		return $GLOBALS['az_smtp_ergebnis'];
	},
	10,
	2
);

global $wpdb;
$versand   = Plugin::instanz()->mailversand;
$protokoll = Plugin::instanz()->mailprotokoll;
$smtp      = Plugin::instanz()->smtp;
$an        = 'aztest_empfaenger@example.test';

$GLOBALS['az_einstellungen']['mail_aktiv']               = true;
$GLOBALS['az_einstellungen']['mail_absender']            = 'aztest-postfach@example.test';
$GLOBALS['az_einstellungen']['mail_wiederholen']         = true;
$GLOBALS['az_einstellungen']['mail_wiederholungen']      = 2;
$GLOBALS['az_einstellungen']['mail_wiederholen_minuten'] = 5;

/**
 * Rohzeile des Mail-Protokolls.
 *
 * @param int $id ID.
 * @return object|null
 */
function az_zeile( int $id ): ?object {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', MailProtokoll::tabelle(), $id ) );
}

/**
 * Macht die Wiederholung eines Eintrags sofort fällig.
 *
 * @param int $id ID.
 * @return void
 */
function az_faellig( int $id ): void {
	global $wpdb;
	$wpdb->update( MailProtokoll::tabelle(), array( 'naechster_versuch' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $id ) );
}

// Einordnung der Fehler.
az_pruefen( Mailversand::voruebergehend( new GraphFehler( 'x', 503 ) ) && Mailversand::voruebergehend( new GraphFehler( 'x', 0 ) ) && Mailversand::voruebergehend( new GraphFehler( 'x', 429 ) ), 'Vorübergehend: 503, Verbindung, 429' );
az_pruefen( ! Mailversand::voruebergehend( new GraphFehler( 'x', 403 ) ) && ! Mailversand::voruebergehend( new GraphFehler( 'x', 400 ) ) && ! Mailversand::voruebergehend( new RuntimeException( 'x' ) ), 'Dauerhaft: 403, 400, andere Fehler' );

// Vorübergehender Fehler: Wiederholung geplant, wp_mail() meldet trotzdem den Fehler.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 503 );
$ok                   = wp_mail( $an, 'AZTEST Wiederholung', 'Text' );
$GLOBALS['az_fehler'] = array();
$id                   = (int) ( $protokoll->letzte( 1 )[0]->id ?? 0 );
$z                    = az_zeile( $id );
az_pruefen( ! $ok && MailProtokoll::FEHLER === $z->status && null !== $z->naechster_versuch && null !== $z->inhalt, '503: gescheitert, Inhalt gespeichert, Wiederholung geplant' );
$abstand = strtotime( $z->naechster_versuch . ' UTC' ) - time();
az_pruefen( $abstand > 240 && $abstand <= 300, 'Abstand 5 Minuten (' . $abstand . ' s)' );
az_pruefen( str_contains( (string) $z->meldung, 'Automatische Wiederholung geplant' ), 'Meldung nennt die Wiederholung' );
$geplant = (int) wp_next_scheduled( Mailversand::WIEDERHOLEN_HOOK );
az_pruefen( $geplant > 0 && $geplant <= strtotime( $z->naechster_versuch . ' UTC' ), 'Cron geplant' );

// Dauerhafter Fehler: keine Wiederholung.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 400 );
wp_mail( $an, 'AZTEST Dauerhaft', 'Text' );
$GLOBALS['az_fehler'] = array();
$id_dauerhaft         = (int) ( $protokoll->letzte( 1 )[0]->id ?? 0 );
$z                    = az_zeile( $id_dauerhaft );
az_pruefen( null === $z->naechster_versuch && null !== $z->inhalt, '400: keine Wiederholung, Inhalt für „Nicht zugestellt“' );

// Wiederholung ausgeschaltet: nichts geplant.
$GLOBALS['az_einstellungen']['mail_wiederholen'] = false;
$GLOBALS['az_fehler']                            = array( '#/sendMail$#' => 503 );
wp_mail( $an, 'AZTEST Aus', 'Text' );
$GLOBALS['az_fehler']                            = array();
$GLOBALS['az_einstellungen']['mail_wiederholen'] = true;
az_pruefen( null === az_zeile( (int) $protokoll->letzte( 1 )[0]->id )->naechster_versuch, 'Wiederholung aus: nichts geplant' );

// Cron: noch nicht fällig → nichts passiert.
$GLOBALS['az_mails'] = array();
az_pruefen( 0 === $versand->wiederholen() && array() === $GLOBALS['az_mails'], 'Nicht fällig: kein Versuch' );

// Cron: fällig, Graph weiter 503 → Versuch 1 gescheitert, Versuch 2 geplant.
az_faellig( $id );
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 503 );
$versand->wiederholen();
$GLOBALS['az_fehler'] = array();
$z                    = az_zeile( $id );
az_pruefen( 1 === (int) $z->versuche && null !== $z->naechster_versuch && str_contains( (string) $z->meldung, 'Wiederholung 1 am' ), 'Wiederholung 1 gescheitert, nächste geplant' );

// Cron: fällig, Graph klappt → zugestellt, Eintrag fortgeschrieben.
az_faellig( $id );
$GLOBALS['az_mails'] = array();
az_pruefen( 1 === $versand->wiederholen(), 'Wiederholung 2: zugestellt' );
$z = az_zeile( $id );
az_pruefen( MailProtokoll::GESENDET === $z->status && null === $z->inhalt && null === $z->naechster_versuch && 2 === (int) $z->versuche && str_contains( (string) $z->meldung, 'Zugestellt bei Wiederholung 2' ), 'Eintrag: gesendet, Inhalt gelöscht, Versuche' );
az_pruefen( 'AZTEST Wiederholung' === ( $GLOBALS['az_mails'][0]['daten']['message']['subject'] ?? '' ), 'Gesendet über Graph mit Betreff' );

// Letzter Versuch scheitert, ohne SMTP: keine weiteren Versuche.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 503 );
wp_mail( $an, 'AZTEST Erschöpft', 'Text' );
$id2 = (int) $protokoll->letzte( 1 )[0]->id;
az_faellig( $id2 );
$versand->wiederholen();
az_faellig( $id2 );
$versand->wiederholen();
$GLOBALS['az_fehler'] = array();
$z                    = az_zeile( $id2 );
az_pruefen( 2 === (int) $z->versuche && null === $z->naechster_versuch && null !== $z->inhalt && str_contains( (string) $z->meldung, 'Keine weiteren automatischen Versuche' ), 'Alle Versuche gescheitert: bleibt in „Nicht zugestellt“' );

// SMTP-Einstellungen.
$GLOBALS['az_einstellungen']['smtp_aktiv']            = true;
$GLOBALS['az_einstellungen']['smtp_host']             = 'smtp.example.test';
$GLOBALS['az_einstellungen']['smtp_port']             = 587;
$GLOBALS['az_einstellungen']['smtp_verschluesselung'] = 'tls';
$GLOBALS['az_einstellungen']['smtp_benutzer']         = 'aztest-smtp';
$GLOBALS['az_einstellungen']['smtp_passwort']         = Tresor::verschluesseln( 'geheim-123' );
$GLOBALS['az_einstellungen']['smtp_absender']         = 'aztest-smtp@example.test';
az_pruefen( $smtp->aktiv() && 'geheim-123' === $smtp->passwort(), 'SMTP aktiv, Passwort entschlüsselt' );

// Nach allen Versuchen: SMTP.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 503 );
wp_mail( $an, 'AZTEST Per SMTP', '<p>Hallo</p>', array( 'Content-Type: text/html; charset=UTF-8', 'Cc: aztest_cc@example.test' ) );
$id3 = (int) $protokoll->letzte( 1 )[0]->id;
az_pruefen( array() === $GLOBALS['az_smtp'] && null !== az_zeile( $id3 )->naechster_versuch, 'Vorübergehender Fehler: erst Wiederholung, noch kein SMTP' );
az_faellig( $id3 );
$versand->wiederholen();
az_faellig( $id3 );
$versand->wiederholen();
$GLOBALS['az_fehler'] = array();
$z                    = az_zeile( $id3 );
$m                    = $GLOBALS['az_smtp'][0] ?? null;
az_pruefen( MailProtokoll::GESENDET === $z->status && 'smtp' === $z->verfahren && null === $z->inhalt && str_contains( (string) $z->meldung, 'Per SMTP zugestellt' ), 'Nach dem letzten Versuch: per SMTP zugestellt' );
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaften von PHPMailer.
az_pruefen(
	$m && 'smtp.example.test' === $m->Host && 587 === $m->Port && 'tls' === $m->SMTPSecure && $m->SMTPAuth && 'aztest-smtp' === $m->Username && 'geheim-123' === $m->Password,
	'SMTP: Server, Port, STARTTLS, Anmeldung'
);
az_pruefen(
	$m && 'aztest-smtp@example.test' === $m->From && 'AZTEST Per SMTP' === $m->Subject && 'text/html' === $m->ContentType && ( $m->getToAddresses()[0][0] ?? '' ) === $an && 'aztest_cc@example.test' === ( $m->getCcAddresses()[0][0] ?? '' ),
	'SMTP: Absender, Betreff, HTML, An, Cc'
);

// Dauerhafter Fehler mit SMTP: sofort SMTP, wp_mail() gilt als erfolgreich.
$GLOBALS['az_smtp'] = array();
$datei              = trailingslashit( get_temp_dir() ) . 'aztest-smtp.txt';
file_put_contents( $datei, 'Anhang' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 401 );
$ok                   = wp_mail( $an, 'AZTEST Secret abgelaufen', 'Text', array(), array( $datei ) );
$GLOBALS['az_fehler'] = array();
$z                    = az_zeile( (int) $protokoll->letzte( 1 )[0]->id );
$m                    = $GLOBALS['az_smtp'][0] ?? null;
az_pruefen( $ok && MailProtokoll::GESENDET === $z->status && 'smtp' === $z->verfahren && null === $z->inhalt && 'aztest-smtp@example.test' === $z->absender, 'Dauerhafter Fehler: sofort per SMTP, wp_mail() true' );
az_pruefen( $m && 'aztest-smtp.txt' === ( $m->getAttachments()[0][2] ?? '' ) && 'text/plain' === $m->ContentType, 'SMTP: Anhang, Text-Mail' );
// phpcs:enable
wp_delete_file( $datei );

// SMTP scheitert auch: bleibt in „Nicht zugestellt“, Meldung nennt beides.
$GLOBALS['az_smtp_ergebnis'] = 'SMTP: Verbindung abgelehnt';
$GLOBALS['az_fehler']        = array( '#/sendMail$#' => 401 );
$ok                          = wp_mail( $an, 'AZTEST Beides', 'Text' );
$GLOBALS['az_fehler']        = array();
$GLOBALS['az_smtp_ergebnis'] = true;
$z                           = az_zeile( (int) $protokoll->letzte( 1 )[0]->id );
az_pruefen( ! $ok && MailProtokoll::FEHLER === $z->status && null !== $z->inhalt && str_contains( (string) $z->meldung, 'Verbindung abgelehnt' ), 'Graph und SMTP scheitern: gespeichert, beide Fehler' );

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaften von PHPMailer.
// Verschlüsselung „keine“ und ohne Anmeldung.
$GLOBALS['az_einstellungen']['smtp_verschluesselung'] = 'keine';
$GLOBALS['az_einstellungen']['smtp_benutzer']         = '';
$GLOBALS['az_smtp']                                   = array();
az_pruefen( true === $smtp->senden( (array) $versand->ablage( (int) $z->id ) ), 'SMTP direkt mit gespeicherter Mail' );
$m = $GLOBALS['az_smtp'][0] ?? null;
az_pruefen( $m && '' === $m->SMTPSecure && false === $m->SMTPAutoTLS && false === $m->SMTPAuth, 'SMTP: ohne Verschlüsselung und Anmeldung' );
az_pruefen( $m && array() === $m->SMTPOptions, 'Zertifikate werden standardmäßig geprüft' );

// Alle Zertifikate akzeptieren.
$GLOBALS['az_einstellungen']['smtp_verschluesselung'] = 'ssl';
$GLOBALS['az_einstellungen']['smtp_alle_zertifikate'] = true;
$GLOBALS['az_smtp']                                   = array();
$smtp->senden( (array) $versand->ablage( (int) $z->id ) );
$m = $GLOBALS['az_smtp'][0] ?? null;
az_pruefen( $m && 'ssl' === $m->SMTPSecure && false === ( $m->SMTPOptions['ssl']['verify_peer'] ?? null ) && false === ( $m->SMTPOptions['ssl']['verify_peer_name'] ?? null ), 'Alle Zertifikate akzeptieren: keine Prüfung von Zertifikat und Name' );
$GLOBALS['az_einstellungen']['smtp_alle_zertifikate'] = false;
// phpcs:enable

// Verbindungsfehler bei TLS bekommt einen Hinweis zum Zertifikat (echter Fehler von PHPMailer, nur lokal).
$GLOBALS['az_einstellungen']['smtp_host'] = '127.0.0.1';
$GLOBALS['az_einstellungen']['smtp_port'] = 9;
$GLOBALS['az_smtp_ergebnis']              = null;
$fehler                                   = $smtp->senden( (array) $versand->ablage( (int) $z->id ) );
$GLOBALS['az_smtp_ergebnis']              = true;
az_pruefen( is_string( $fehler ) && str_contains( $fehler, 'Alle Zertifikate akzeptieren' ), 'Verbindungsfehler mit TLS: Hinweis zum Zertifikat' );
$GLOBALS['az_einstellungen']['smtp_host'] = 'smtp.example.test';
$GLOBALS['az_einstellungen']['smtp_port'] = 465;

// SMTP sofort: vorübergehender Fehler geht gleich per SMTP raus.
$GLOBALS['az_einstellungen']['smtp_sofort'] = true;
$GLOBALS['az_smtp']                         = array();
$GLOBALS['az_fehler']                       = array( '#/sendMail$#' => 503 );
$ok = wp_mail( $an, 'AZTEST Sofort', 'Text' );
$z  = az_zeile( (int) $protokoll->letzte( 1 )[0]->id );
az_pruefen( $ok && 1 === count( $GLOBALS['az_smtp'] ) && MailProtokoll::GESENDET === $z->status && 'smtp' === $z->verfahren && null === $z->naechster_versuch && null === $z->inhalt, 'SMTP sofort: 503 → per SMTP zugestellt, wp_mail() true, keine Wiederholung' );
// SMTP scheitert: Wiederholung über Graph bleibt geplant.
$GLOBALS['az_smtp_ergebnis'] = 'SMTP: abgelehnt';
$ok                          = wp_mail( $an, 'AZTEST Sofort 2', 'Text' );
$GLOBALS['az_smtp_ergebnis'] = true;
$z                           = az_zeile( (int) $protokoll->letzte( 1 )[0]->id );
az_pruefen( ! $ok && MailProtokoll::FEHLER === $z->status && null !== $z->naechster_versuch && null !== $z->inhalt && str_contains( (string) $z->meldung, 'SMTP: abgelehnt' ), 'SMTP sofort scheitert: Wiederholung geplant' );
$wpdb->update( MailProtokoll::tabelle(), array( 'naechster_versuch' => null ), array( 'id' => (int) $z->id ) );
$GLOBALS['az_einstellungen']['smtp_sofort'] = false;
$GLOBALS['az_smtp']                         = array();
wp_mail( $an, 'AZTEST Nicht sofort', 'Text' );
$GLOBALS['az_fehler'] = array();
az_pruefen( array() === $GLOBALS['az_smtp'] && null !== az_zeile( (int) $protokoll->letzte( 1 )[0]->id )->naechster_versuch, 'Ohne SMTP sofort: erst Wiederholung' );
$wpdb->update( MailProtokoll::tabelle(), array( 'naechster_versuch' => null ), array( 'id' => (int) $protokoll->letzte( 1 )[0]->id ) );

// Erneut senden von Hand: Graph scheitert → SMTP.
$GLOBALS['az_einstellungen']['smtp_verschluesselung'] = 'tls';
$GLOBALS['az_fehler']                                 = array( '#/sendMail$#' => 404 );
$GLOBALS['az_einstellungen']['smtp_aktiv']            = false;
wp_mail( $an, 'AZTEST Von Hand', 'Text' );
$id_h                                      = (int) $protokoll->letzte( 1 )[0]->id;
$GLOBALS['az_einstellungen']['smtp_aktiv'] = true;
$GLOBALS['az_smtp']                        = array();
az_pruefen( true === $versand->erneut_senden( $id_h ) && 1 === count( $GLOBALS['az_smtp'] ), 'Erneut senden: Graph 404, per SMTP zugestellt' );
$t = $protokoll->letzte( 1 )[0];
az_pruefen( 'erneut' === $t->ausloeser && MailProtokoll::GESENDET === $t->status && 'smtp' === $t->verfahren && 'aztest-smtp@example.test' === $t->absender && str_contains( (string) $t->meldung, 'per SMTP' ), 'Erneut senden per SMTP im Protokoll' );
az_pruefen( null === az_zeile( $id_h )->inhalt, 'Erneut senden per SMTP: Inhalt gelöscht' );

// Graph und SMTP scheitern: Mail bleibt gespeichert, beide Fehler.
$GLOBALS['az_einstellungen']['smtp_aktiv'] = false;
wp_mail( $an, 'AZTEST Von Hand 2', 'Text' );
$GLOBALS['az_einstellungen']['smtp_aktiv'] = true;
$id_h2                                     = (int) $protokoll->letzte( 1 )[0]->id;
$GLOBALS['az_smtp_ergebnis']               = 'SMTP: abgelehnt';
$fehler                                    = $versand->erneut_senden( $id_h2 );
$GLOBALS['az_smtp_ergebnis']               = true;
az_pruefen( is_string( $fehler ) && str_contains( $fehler, 'AZTEST-Fehler' ), 'Erneut senden: Graph-Fehler gemeldet' );
az_pruefen( str_contains( (string) $fehler, 'SMTP: abgelehnt' ) && null !== az_zeile( $id_h2 )->inhalt, 'Erneut senden: SMTP-Fehler gemeldet, Mail bleibt gespeichert' );
$GLOBALS['az_fehler'] = array();

// Graph aus, nur SMTP: erneut senden geht trotzdem.
$GLOBALS['az_einstellungen']['mail_aktiv'] = false;
$GLOBALS['az_mails']                       = array();
az_pruefen( true === $versand->erneut_senden( $id_h2 ) && array() === $GLOBALS['az_mails'], 'Graph aus: erneut senden nur per SMTP' );
$GLOBALS['az_einstellungen']['mail_aktiv'] = true;

// SMTP-Testmail ohne Graph, mit Protokoll.
$GLOBALS['az_smtp']  = array();
$GLOBALS['az_mails'] = array();
az_pruefen( true === $versand->smtp_testmail( $an ) && array() === $GLOBALS['az_mails'], 'SMTP-Testmail gesendet, Graph nicht benutzt' );
$m = $GLOBALS['az_smtp'][0] ?? null;
// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
az_pruefen( $m && 'aztest-smtp@example.test' === $m->From && ( $m->getToAddresses()[0][0] ?? '' ) === $an && str_contains( $m->Body, 'smtp.example.test' ), 'SMTP-Testmail: Absender, Empfänger, Text' );
$t = $protokoll->letzte( 1 )[0];
az_pruefen( 'test' === $t->ausloeser && MailProtokoll::GESENDET === $t->status && 'smtp' === $t->verfahren && 'aztest-smtp@example.test' === $t->absender, 'SMTP-Testmail im Mail-Protokoll' );
$GLOBALS['az_smtp_ergebnis'] = 'SMTP: Authentifizierung fehlgeschlagen';
$fehler                      = $versand->smtp_testmail( $an );
$GLOBALS['az_smtp_ergebnis'] = true;
az_pruefen( 'SMTP: Authentifizierung fehlgeschlagen' === $fehler && MailProtokoll::FEHLER === $protokoll->letzte( 1 )[0]->status && null === az_zeile( (int) $protokoll->letzte( 1 )[0]->id )->inhalt, 'SMTP-Testmail gescheitert: Fehler im Protokoll, nichts gespeichert' );
az_pruefen( true !== $versand->smtp_testmail( 'kaputt' ), 'SMTP-Testmail: ungültiger Empfänger' );

$GLOBALS['az_einstellungen']['smtp_host'] = '';
az_pruefen( ! $smtp->aktiv() && true !== $smtp->senden( (array) $versand->ablage( (int) $z->id ) ) && true !== $versand->smtp_testmail( $an ), 'Ohne Server: SMTP nicht aktiv' );
$GLOBALS['az_einstellungen']['smtp_aktiv'] = false;

// Einstellungen bereinigen (ohne zu speichern).
$einstellungen = Plugin::instanz()->einstellungen;
$b             = $einstellungen->bereinigen(
	array(
		'_tab'                     => 'mail',
		'mail_wiederholen'         => '1',
		'mail_wiederholungen'      => '9',
		'mail_wiederholen_minuten' => '0',
		'smtp_aktiv'               => '1',
		'smtp_host'                => ' SMTP.Example.TEST/<x> ',
		'smtp_port'                => '99999',
		'smtp_verschluesselung'    => 'quatsch',
		'smtp_passwort'            => 'neu-456',
		'smtp_absender'            => 'kaputt',
	)
);
az_pruefen( 5 === $b['mail_wiederholungen'] && 1 === $b['mail_wiederholen_minuten'] && 'smtp.example.testx' === $b['smtp_host'] && 65535 === $b['smtp_port'] && 'tls' === $b['smtp_verschluesselung'] && '' === $b['smtp_absender'], 'Bereinigung: Grenzen, Server, Verschlüsselung, Absender' );
az_pruefen( str_starts_with( $b['smtp_passwort'], 'v1:' ) && 'neu-456' === Tresor::entschluesseln( $b['smtp_passwort'] ), 'Bereinigung: Passwort verschlüsselt gespeichert' );
$zweimal = $einstellungen->bereinigen(
	array(
		'_tab'          => 'mail',
		'smtp_passwort' => $b['smtp_passwort'],
	)
);
az_pruefen( $b['smtp_passwort'] === $zweimal['smtp_passwort'], 'Bereinigung: schon verschlüsselt bleibt unverändert' );
$GLOBALS['az_einstellungen']['smtp_passwort'] = $b['smtp_passwort'];
$behalten                                     = $einstellungen->bereinigen(
	array(
		'_tab'          => 'mail',
		'smtp_passwort' => '',
	)
);
$loeschen                                     = $einstellungen->bereinigen(
	array(
		'_tab'                   => 'mail',
		'smtp_passwort'          => '',
		'smtp_passwort_loeschen' => '1',
	)
);
az_pruefen( $b['smtp_passwort'] === $behalten['smtp_passwort'] && '' === $loeschen['smtp_passwort'], 'Bereinigung: leer behält, „löschen“ entfernt' );
$andere = $einstellungen->bereinigen( array( '_tab' => 'konfiguration' ) );
az_pruefen( $b['smtp_passwort'] === $andere['smtp_passwort'], 'Anderer Tab lässt das Passwort unverändert' );

// Fehlertexte stehen als Klartext im Protokoll (nicht doppelt maskiert).
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 400 );
wp_mail( $an, 'AZTEST Klartext', 'Text' );
$GLOBALS['az_fehler'] = array();
$meldung              = (string) az_zeile( (int) $protokoll->letzte( 1 )[0]->id )->meldung;
az_pruefen( ! str_contains( $meldung, '&#039;' ) && ! str_contains( $meldung, '&quot;' ) && ! str_contains( $meldung, '&amp;' ), 'Meldung ohne HTML-Entities' );
$id_k = $protokoll->schreiben(
	array(
		'ausloeser'  => 'test',
		'status'     => MailProtokoll::FEHLER,
		'absender'   => 'aztest-postfach@example.test',
		'empfaenger' => $an,
		'betreff'    => 'AZTEST Entities',
		'meldung'    => esc_html( "The requested user 'x' is invalid." ),
	)
);
az_pruefen( "The requested user 'x' is invalid." === az_zeile( $id_k )->meldung, 'Mail-Protokoll: maskierte Meldung als Klartext gespeichert' );
az_pruefen( "a'b" === \Hbaes\EntraSync\Protokoll::meldung( array( 'fehler' => array( esc_html( "a'b" ) ) ) ), 'Abgleichsprotokoll: Klartext' );

// Aufräumen beendet auch geplante Wiederholungen.
$GLOBALS['az_fehler'] = array( '#/sendMail$#' => 503 );
wp_mail( $an, 'AZTEST Alt', 'Text' );
$GLOBALS['az_fehler'] = array();
$id4                  = (int) $protokoll->letzte( 1 )[0]->id;
$wpdb->update( MailProtokoll::tabelle(), array( 'zeitpunkt' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $id4 ) );
$protokoll->aufraeumen();
$z = az_zeile( $id4 );
az_pruefen( null === $z->inhalt && null === $z->naechster_versuch, 'Aufräumen: Inhalt und Wiederholung nach 30 Tagen weg' );

// Cron wird entfernt, wenn nichts mehr ansteht (nur Testeinträge betroffen, der Bootstrap stellt den Stand wieder her).
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET naechster_versuch = NULL WHERE absender = %s', MailProtokoll::tabelle(), 'aztest-postfach@example.test' ) );
if ( 0 === $protokoll->naechste_wiederholung() ) {
	az_pruefen( 0 === $versand->wiederholung_planen() && ! wp_next_scheduled( Mailversand::WIEDERHOLEN_HOOK ), 'Nichts fällig: Cron entfernt' );
}
