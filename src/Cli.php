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
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung,
		private readonly Protokoll $protokoll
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
	 * Gleicht nur die Gruppen als Rollen ab (Azure-Rollen und Zuweisungen der vorhandenen, verknüpften Benutzer).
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
		\WP_CLI::log( 'Deaktivierte ohne Inhalte löschen: ' . ( $werte['deaktivierte_loeschen'] ? 'ja' : 'nein' ) );
		\WP_CLI::log( 'Intervall:     ' . $werte['intervall'] );
		\WP_CLI::log( 'Nächster Lauf: ' . ( $naechst ? wp_date( 'Y-m-d H:i:s', $naechst ) : '–' ) );
		\WP_CLI::log( 'Letzter Lauf:  ' . ( $letzter ? $letzter->zeitpunkt . ' UTC, ' . $letzter->ausloeser . ', ' . $letzter->status : '–' ) );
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
			array( 'id', 'zeitpunkt', 'ausloeser', 'status', 'angelegt', 'aktualisiert', 'deaktiviert', 'reaktiviert', 'geloescht', 'probelauf', 'meldung' )
		);
	}
}
