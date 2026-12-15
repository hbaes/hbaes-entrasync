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
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung,
		private readonly Protokoll $protokoll,
		private readonly Mailversand $mailversand,
		private readonly MailProtokoll $mailprotokoll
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
		\WP_CLI::log( 'Nachlauf:      ' . ( $nachlauf ? wp_date( 'Y-m-d H:i:s', $nachlauf ) . ' (nach Drosselung)' : '–' ) );
		\WP_CLI::log( 'SSO:           ' . ( $werte['sso_aktiv'] ? 'an' . ( $werte['sso_abmelden'] ? ', Abmeldung in beide Richtungen' : '' ) : 'aus' ) );
		\WP_CLI::log( 'Letzter Lauf:  ' . ( $letzter ? $letzter->zeitpunkt . ' UTC, ' . $letzter->ausloeser . ', ' . $letzter->status : '–' ) );
		\WP_CLI::log(
			'E-Mail über Graph: ' . ( $this->mailversand->aktiv()
				? 'an, als ' . $werte['mail_absender'] . ( $werte['mail_gesendete_speichern'] ? ', in Gesendete Elemente' : '' )
				: ( $werte['mail_aktiv'] ? 'eingeschaltet, aber unvollständig (Zugangsdaten bzw. Absenderpostfach)' : 'aus' ) )
		);
	}

	/**
	 * Sendet eine Testmail über Microsoft Graph.
	 *
	 * ## OPTIONS
	 *
	 * <an>
	 * : Empfängeradresse.
	 *
	 * ## EXAMPLES
	 *
	 *     studio wp azuresync testmail ich@firma.de
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function testmail( array $args, array $assoc ): void {
		$ergebnis = $this->mailversand->testmail( (string) ( $args[0] ?? '' ) );
		if ( true !== $ergebnis ) {
			\WP_CLI::error( $ergebnis );
		}
		\WP_CLI::success( 'Testmail an ' . $args[0] . ' gesendet.' );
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
