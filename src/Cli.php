<?php
/**
 * WP-CLI-Befehle (studio wp azuresync …).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Synchronisiert WordPress-Benutzer mit Microsoft Entra ID.
 */
final class Cli {

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen    $einstellungen    Einstellungen.
	 * @param Synchronisierung $synchronisierung Synchronisierung.
	 * @param Protokoll        $protokoll        Protokoll.
	 * @param Mailversand      $mailversand      E-Mail-Versand über Graph.
	 * @param MailProtokoll    $mailprotokoll    Mail-Protokoll.
	 * @param SecretAblauf     $secretablauf     Ablauf des Client-Secrets.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung,
		private readonly Protokoll $protokoll,
		private readonly Mailversand $mailversand,
		private readonly MailProtokoll $mailprotokoll,
		private readonly SecretAblauf $secretablauf
	) {
	}

	/**
	 * Führt den Abgleich aus.
	 *
	 * ## OPTIONS
	 *
	 * [--probelauf]
	 * : Nur anzeigen, was sich ändern würde.
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync ausfuehren --probelauf
	 *
	 * @alias run
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function ausfuehren( array $args, array $assoc ): void {
		$ergebnis = $this->synchronisierung->ausfuehren( 'cli', ! empty( $assoc['probelauf'] ) );

		foreach ( array( 'angelegt', 'aktualisiert', 'deaktiviert', 'reaktiviert', 'geloescht', 'unveraendert' ) as $zaehler ) {
			\WP_CLI::log( sprintf( '%-13s %d', $zaehler . ':', $ergebnis[ $zaehler ] ) );
		}
		foreach ( $ergebnis['hinweise'] as $hinweis ) {
			\WP_CLI::log( $hinweis );
		}
		foreach ( $ergebnis['fehler'] as $fehler ) {
			\WP_CLI::warning( $fehler );
		}

		$text = $ergebnis['probelauf'] ? 'Probelauf' : 'Synchronisierung';
		if ( in_array( $ergebnis['status'], array( 'fehler', 'uebersprungen' ), true ) ) {
			\WP_CLI::error( $text . ': ' . $ergebnis['status'] );
		}
		\WP_CLI::success( $text . ': ' . $ergebnis['status'] );
	}

	/**
	 * Gleicht nur die Gruppen ab: Azure-Rollen, Zuweisungen und Rollenzuordnung der vorhandenen, verknüpften Benutzer.
	 *
	 * ## OPTIONS
	 *
	 * [--probelauf]
	 * : Nur anzeigen, was sich ändern würde.
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync gruppen --probelauf
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function gruppen( array $args, array $assoc ): void {
		$ergebnis = $this->synchronisierung->gruppen_ausfuehren( 'cli', ! empty( $assoc['probelauf'] ) );
		foreach ( $ergebnis['hinweise'] as $hinweis ) {
			\WP_CLI::log( $hinweis );
		}
		foreach ( $ergebnis['fehler'] as $fehler ) {
			\WP_CLI::warning( $fehler );
		}
		$text = $ergebnis['probelauf'] ? 'Probelauf (Gruppen)' : 'Gruppenabgleich';
		if ( in_array( $ergebnis['status'], array( 'fehler', 'uebersprungen' ), true ) ) {
			\WP_CLI::error( $text . ': ' . $ergebnis['status'] );
		}
		\WP_CLI::success( $text . ': ' . $ergebnis['status'] );
	}

	/**
	 * Zeigt Konfiguration, nächsten Cron-Lauf und letzten Protokolleintrag.
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function status( array $args, array $assoc ): void {
		$werte   = $this->einstellungen->alle();
		$naechst = wp_next_scheduled( Plugin::CRON_HOOK );
		$letzter = $this->protokoll->letzte( 1 )[0] ?? null;

		\WP_CLI::log( 'Zugangsdaten:  ' . ( $this->einstellungen->vollstaendig() ? 'vollständig' : 'unvollständig' ) );
		\WP_CLI::log( 'Secret aus:    ' . ( $this->einstellungen->secret_aus_konstante() ? 'wp-config.php' : 'Option' ) );
		\WP_CLI::log( 'Secret läuft ab: ' . $this->secret_ablauf_text() );
		\WP_CLI::log( 'Gruppe:        ' . ( '' !== $werte['gruppe_id'] ? $werte['gruppe_id'] : '(alle Benutzer)' ) );
		\WP_CLI::log( 'Standardrolle: ' . $werte['standardrolle'] );
		\WP_CLI::log( 'Neue Benutzer:      ' . ( $werte['benutzer_anlegen'] ? 'anlegen' : 'nicht anlegen' ) );
		\WP_CLI::log( 'Über Login zuordnen: ' . ( $werte['login_zuordnen'] ? 'ja' : 'nein' ) );
		foreach ( array( 'kontenzuordnung', 'benutzer_whitelist', 'benutzer_blacklist', 'gruppen_whitelist', 'gruppen_blacklist' ) as $liste ) {
			\WP_CLI::log( str_pad( ucfirst( str_replace( '_', '-', $liste ) ) . ':', 20 ) . ( $werte[ $liste ] ? implode( ' | ', $werte[ $liste ] ) : '(leer)' ) );
		}
		$zuordnung = array();
		foreach ( $this->einstellungen->rollenzuordnung() as $gruppe => $rollen ) {
			$zuordnung[] = $gruppe . ' → ' . implode( ', ', $rollen );
		}
		\WP_CLI::log( 'Rollenzuordnung:    ' . ( $zuordnung ? implode( ' | ', $zuordnung ) : '(leer)' ) );
		\WP_CLI::log( 'Deaktivierte ohne Inhalte löschen: ' . ( $werte['deaktivierte_loeschen'] ? 'ja, nach ' . (int) $werte['loeschfrist_tage'] . ' Tagen' : 'nein' ) );
		\WP_CLI::log( 'Intervall:     ' . $werte['intervall'] );
		\WP_CLI::log( 'Nächster Lauf: ' . ( $naechst ? wp_date( 'Y-m-d H:i:s', $naechst ) : '–' ) );
		$nachlauf = wp_next_scheduled( Plugin::NACHLAUF_HOOK );
		$gruppen  = wp_next_scheduled( Plugin::NACHLAUF_GRUPPEN_HOOK );
		$einzeln  = Synchronisierung::benutzer_nachlaeufe();
		\WP_CLI::log( 'Nachlauf:      ' . ( $nachlauf ? wp_date( 'Y-m-d H:i:s', $nachlauf ) . ' (nach Drosselung)' : '–' ) . ( $gruppen ? ', nur Gruppen: ' . wp_date( 'Y-m-d H:i:s', $gruppen ) : '' ) . ( $einzeln ? ', Einzelabgleich: ' . count( $einzeln ) . ' Benutzer, nächster ' . wp_date( 'Y-m-d H:i:s', min( $einzeln ) ) : '' ) );
		\WP_CLI::log( 'SSO:           ' . ( $werte['sso_aktiv'] ? 'an' . ( $werte['sso_abmelden'] ? ', Abmeldung in beide Richtungen' : '' ) : 'aus' ) );
		\WP_CLI::log( 'Letzter Lauf:  ' . ( $letzter ? $letzter->zeitpunkt . ' UTC, ' . $letzter->ausloeser . ', ' . $letzter->status : '–' ) );
		\WP_CLI::log(
			'E-Mail über Graph: ' . ( $this->mailversand->aktiv()
				? 'an, als ' . $werte['mail_absender'] . ( $werte['mail_gesendete_speichern'] ? ', in Gesendete Elemente' : '' )
				: ( $werte['mail_aktiv'] ? 'eingeschaltet, aber unvollständig (Zugangsdaten bzw. Absenderpostfach)' : 'aus' ) )
		);
		$bericht = wp_next_scheduled( Bericht::HOOK );
		$smtp    = Plugin::instanz()->smtp;
		\WP_CLI::log( 'Wiederholung: ' . ( $werte['mail_wiederholen'] ? 'bis zu ' . (int) $werte['mail_wiederholungen'] . ' Versuche im Abstand von ' . (int) $werte['mail_wiederholen_minuten'] . ' min' : 'aus' ) . ', nicht zugestellt: ' . $this->mailprotokoll->anzahl_nicht_zugestellt() );
		\WP_CLI::log( 'SMTP-Ausweichweg: ' . ( $smtp->aktiv() ? $werte['smtp_host'] . ':' . (int) $werte['smtp_port'] . ' (' . $werte['smtp_verschluesselung'] . ( $werte['smtp_alle_zertifikate'] ? ', alle Zertifikate' : '' ) . '), als ' . $smtp->absender() : ( $werte['smtp_aktiv'] ? 'eingeschaltet, aber unvollständig (Server bzw. Absender)' : 'aus' ) ) );
		\WP_CLI::log( 'Zusammenfassung: ' . ( 'aus' === $werte['bericht_intervall'] ? 'aus' : $werte['bericht_intervall'] . ', nächste ' . ( $bericht ? wp_date( 'Y-m-d H:i', $bericht ) : '–' ) . ', an ' . implode( ', ', Plugin::instanz()->bericht->empfaenger() ) ) );
	}

	/**
	 * Ablauf des Client-Secrets für status: Datum, Resttage und Quelle bzw. warum er unbekannt ist.
	 *
	 * @return string
	 */
	private function secret_ablauf_text(): string {
		if ( ! $this->einstellungen->vollstaendig() ) {
			return '–';
		}
		$ablauf = $this->secretablauf->ablauf();
		if ( null === $ablauf ) {
			$stand = $this->secretablauf->stand( false );
			return 'unbekannt' . ( null !== $stand && '' !== $stand['fehler'] ? ' (' . $stand['fehler'] . ')' : ' (verwendetes Secret in Entra ID nicht gefunden)' );
		}
		return wp_date( 'Y-m-d', $ablauf['ende'] )
			. ( $ablauf['tage'] < 0 ? ' (abgelaufen' : ' (in ' . $ablauf['tage'] . ' Tagen' )
			. ', ' . ( 'graph' === $ablauf['quelle'] ? 'aus Entra ID' : 'von Hand eingetragen' ) . ')';
	}

	/**
	 * Sendet eine Testmail über Microsoft Graph bzw. direkt per SMTP.
	 *
	 * ## OPTIONS
	 *
	 * <an>
	 * : Empfängeradresse.
	 *
	 * [--smtp]
	 * : Direkt über den SMTP-Ausweichweg senden, ohne Graph.
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync testmail ich@firma.de
	 *     studio wp azuresync testmail ich@firma.de --smtp
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function testmail( array $args, array $assoc ): void {
		$smtp     = ! empty( $assoc['smtp'] );
		$an       = (string) ( $args[0] ?? '' );
		$ergebnis = $smtp ? $this->mailversand->smtp_testmail( $an ) : $this->mailversand->testmail( $an );
		if ( true !== $ergebnis ) {
			\WP_CLI::error( $ergebnis );
		}
		\WP_CLI::success( ( $smtp ? 'SMTP-Testmail an ' : 'Testmail an ' ) . $an . ' gesendet.' );
	}

	/**
	 * Zeigt bzw. sendet die Zusammenfassung per E-Mail.
	 *
	 * ## OPTIONS
	 *
	 * [--zeitraum=<zeitraum>]
	 * : Zeitraum bis jetzt. Standard: das eingestellte Intervall, sonst taeglich.
	 * ---
	 * options:
	 *   - taeglich
	 *   - woechentlich
	 * ---
	 *
	 * [--senden]
	 * : An die eingestellten Empfänger senden (auch ohne Ereignisse), sonst nur anzeigen.
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync bericht --zeitraum=woechentlich
	 *     studio wp azuresync bericht --senden
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function bericht( array $args, array $assoc ): void {
		$zeitraum = (string) ( $assoc['zeitraum'] ?? $this->einstellungen->wert( 'bericht_intervall' ) );
		$zeitraum = 'woechentlich' === $zeitraum ? 'woechentlich' : 'taeglich';
		$bis      = time();
		$von      = $bis - Bericht::dauer( $zeitraum );
		$bericht  = Plugin::instanz()->bericht;
		if ( empty( $assoc['senden'] ) ) {
			$daten = $bericht->daten( $von, $bis );
			$mail  = Bericht::mail( $daten );
			\WP_CLI::log( $mail['betreff'] );
			\WP_CLI::log( '' );
			\WP_CLI::log( $mail['text'] );
			\WP_CLI::log( '' );
			$nur_fehler = (bool) Plugin::instanz()->einstellungen->wert( 'bericht_nur_fehler' );
			\WP_CLI::log( Bericht::hat_ereignisse( $daten, $nur_fehler ) ? '(würde gesendet)' : ( $nur_fehler ? '(keine Probleme, würde nicht gesendet: nur bei Problemen)' : '(keine Ereignisse, würde nicht gesendet)' ) );
			return;
		}
		$an = $bericht->senden( $von, $bis, true );
		if ( ! $an ) {
			\WP_CLI::error( 'Zusammenfassung nicht gesendet (keine Empfänger oder Versand gescheitert, siehe Mail-Protokoll).' );
		}
		\WP_CLI::success( 'Zusammenfassung an ' . implode( ', ', $an ) . ' gesendet.' );
	}

	/**
	 * Zeigt die letzten Protokolleinträge.
	 *
	 * ## OPTIONS
	 *
	 * [--anzahl=<anzahl>]
	 * : Anzahl der Einträge.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Ausgabeformat.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function protokoll( array $args, array $assoc ): void {
		$zeilen = array_map( static fn( $zeile ) => (array) $zeile, $this->protokoll->letzte( (int) $assoc['anzahl'] ) );
		\WP_CLI\Utils\format_items(
			(string) $assoc['format'],
			$zeilen,
			array( 'id', 'zeitpunkt', 'ausloeser', 'status', 'angelegt', 'aktualisiert', 'deaktiviert', 'reaktiviert', 'geloescht', 'unveraendert', 'probelauf', 'meldung' )
		);
	}

	/**
	 * Zeigt bei einer früheren Deinstallation gesperrte Benutzer und verknüpft sie auf Wunsch wieder.
	 *
	 * Wiederhergestellte Benutzer bekommen ihre Objekt-ID, die Original-E-Mail und die gemerkten Rollen zurück und
	 * gelten als deaktiviert. Der nächste Abgleich reaktiviert sie, wenn sie in Entra ID aktiv sind. Das macht der
	 * Abgleich auch von selbst, sobald er den Benutzer in Entra ID findet.
	 *
	 * ## OPTIONS
	 *
	 * [<login>...]
	 * : Nur diese Benutzer wiederherstellen.
	 *
	 * [--alle]
	 * : Alle gesperrten Benutzer wiederherstellen.
	 *
	 * [--format=<format>]
	 * : Ausgabeformat der Liste.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync gesperrte
	 *     studio wp azuresync gesperrte max.mustermann
	 *     studio wp azuresync gesperrte --alle
	 *
	 * @param array<int, string>   $args  Logins.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function gesperrte( array $args, array $assoc ): void {
		$gesperrt = Synchronisierung::gesperrte();
		if ( ! $args && empty( $assoc['alle'] ) ) {
			$zeilen = array();
			foreach ( $gesperrt as $benutzer ) {
				$seit     = (int) get_user_meta( $benutzer->ID, Synchronisierung::META_GESPERRT_SEIT, true );
				$zeilen[] = array(
					'login'     => $benutzer->user_login,
					'email'     => (string) get_user_meta( $benutzer->ID, Synchronisierung::META_GESPERRT_EMAIL, true ),
					'objekt_id' => (string) get_user_meta( $benutzer->ID, Synchronisierung::META_GESPERRT_OBJEKT_ID, true ),
					'seit'      => $seit > 0 ? wp_date( 'Y-m-d', $seit ) : '',
				);
			}
			if ( ! $zeilen ) {
				\WP_CLI::success( 'Keine gesperrten Benutzer.' );
				return;
			}
			\WP_CLI\Utils\format_items( (string) $assoc['format'], $zeilen, array( 'login', 'email', 'objekt_id', 'seit' ) );
			return;
		}
		$fehler = 0;
		foreach ( $args ? $args : wp_list_pluck( $gesperrt, 'user_login' ) as $login ) {
			$benutzer = get_user_by( 'login', $login );
			if ( ! $benutzer || ! isset( $gesperrt[ $benutzer->ID ] ) ) {
				\WP_CLI::warning( $login . ': nicht gesperrt.' );
				++$fehler;
				continue;
			}
			if ( $this->synchronisierung->wiederherstellen( $benutzer ) ) {
				\WP_CLI::log( $login . ': wiederhergestellt (deaktiviert bis zum nächsten Abgleich).' );
			} else {
				\WP_CLI::warning( $login . ': Objekt-ID ist schon mit einem anderen Konto verknüpft.' );
				++$fehler;
			}
		}
		if ( $fehler ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( 'Fertig. Der nächste Abgleich reaktiviert Benutzer, die in Entra ID aktiv sind.' );
	}

	/**
	 * Zeigt die letzten Einträge des Mail-Protokolls (ohne Inhalt).
	 *
	 * ## OPTIONS
	 *
	 * [--anzahl=<anzahl>]
	 * : Anzahl der Einträge.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Ausgabeformat.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync mailprotokoll --anzahl=50
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function mailprotokoll( array $args, array $assoc ): void {
		$zeilen = array_map( static fn( $zeile ) => (array) $zeile, $this->mailprotokoll->letzte( (int) $assoc['anzahl'] ) );
		\WP_CLI\Utils\format_items(
			(string) $assoc['format'],
			$zeilen,
			array( 'id', 'zeitpunkt', 'ausloeser', 'status', 'verfahren', 'absender', 'empfaenger', 'betreff', 'anhaenge', 'groesse', 'dauer_ms', 'meldung' )
		);
	}
}
